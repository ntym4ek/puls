<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Http\ClientFactory;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис курсов валют из БД и ЦБ РФ (XML_daily)">
// Назначение: возвращает курсы CNY и USD на любую историческую дату из puls_currency_rate;
// для актуального расчёта на сегодня при включённом cbr_enabled запрашивает ЦБ РФ с кэшем в БД
// и безопасно откатывается к последнему сохранённому курсу при отсутствии сети.
//</editor-fold>

/**
 * Сервис получения исторических и текущих курсов валют (CNY, USD, RUB).
 */
final class CbrRateService {

  public function __construct(
    private readonly Connection $database,
    private readonly ClientFactory $httpClientFactory,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Возвращает курсы валют на конкретную дату ('RUB' => 1.0, 'CNY' => ..., 'USD' => ...).
   *
   * @return array{rates: array<string, float>, actual_date: string, from_cbr: bool, is_fallback: bool}
   */
  public function getRatesForDate(string $date, bool $allowCbrFetch = FALSE): array {
    $rates = $this->loadRatesFromDb($date);
    $fromCbr = FALSE;
    $isFallback = FALSE;
    $actualDate = $date;

    if ((!isset($rates['CNY']) || !isset($rates['USD'])) && $allowCbrFetch) {
      $cbrEnabled = (bool) ($this->configFactory->get('puls_import.settings')->get('cbr_enabled') ?? TRUE);
      if ($cbrEnabled && $this->fetchAndCacheFromCbr($date)) {
        $rates = $this->loadRatesFromDb($date);
        $fromCbr = TRUE;
      }
    }

    // Если на точную дату курса нет (выходной/праздник/офлайн), берём ближайший предыдущий курс из БД.
    foreach (['CNY', 'USD'] as $iso) {
      if (empty($rates[$iso])) {
        $fallback = $this->loadNearestPriorRate($iso, $date);
        if ($fallback) {
          $rates[$iso] = $fallback['rate'];
          $actualDate = $fallback['rate_date'];
          $isFallback = TRUE;
        }
      }
    }

    $rates['RUB'] = 1.0;

    return [
      'rates' => $rates,
      'actual_date' => $actualDate,
      'from_cbr' => $fromCbr,
      'is_fallback' => $isFallback,
    ];
  }

  /**
   * Загружает курсы из puls_currency_rate за точную дату.
   *
   * @return array<string, float>
   */
  private function loadRatesFromDb(string $date): array {
    $rows = $this->database->query(
      'SELECT c.iso_code, r.rate
       FROM {puls_currency_rate} r
       INNER JOIN {puls_currency} c ON c.id = r.currency_id
       WHERE r.rate_date = :d',
      [':d' => $date]
    )->fetchAll();

    $out = ['RUB' => 1.0];
    foreach ($rows as $row) {
      $rate = (float) $row->rate;
      if ($rate > 0) {
        $out[strtoupper((string) $row->iso_code)] = $rate;
      }
    }
    return $out;
  }

  /**
   * Находит ближайший известный курс валюты на или до указанной даты.
   *
   * @return array{rate: float, rate_date: string}|null
   */
  private function loadNearestPriorRate(string $isoCode, string $date): ?array {
    $row = $this->database->query(
      'SELECT r.rate, r.rate_date
       FROM {puls_currency_rate} r
       INNER JOIN {puls_currency} c ON c.id = r.currency_id
       WHERE c.iso_code = :iso AND r.rate_date <= :d AND r.rate > 0
       ORDER BY r.rate_date DESC
       LIMIT 1',
      [':iso' => $isoCode, ':d' => $date]
    )->fetchObject();

    if (!$row) {
      $row = $this->database->query(
        'SELECT r.rate, r.rate_date
         FROM {puls_currency_rate} r
         INNER JOIN {puls_currency} c ON c.id = r.currency_id
         WHERE c.iso_code = :iso AND r.rate > 0
         ORDER BY r.rate_date DESC
         LIMIT 1',
        [':iso' => $isoCode]
      )->fetchObject();
    }

    return $row ? ['rate' => (float) $row->rate, 'rate_date' => (string) $row->rate_date] : NULL;
  }

  /**
   * Запрашивает ежедневный XML-справочник ЦБ РФ и сохраняет CNY/USD в БД.
   */
  private function fetchAndCacheFromCbr(string $date): bool {
    $ts = strtotime($date);
    if ($ts === FALSE) {
      return FALSE;
    }

    $url = 'https://www.cbr.ru/scripts/XML_daily.asp?date_req=' . date('d/m/Y', $ts);
    try {
      $client = $this->httpClientFactory->fromOptions(['timeout' => 3.0, 'connect_timeout' => 2.0]);
      $response = $client->request('GET', $url);
      if ($response->getStatusCode() !== 200) {
        return FALSE;
      }
      $body = (string) $response->getBody();
      $xml = @simplexml_load_string($body);
      if (!$xml || empty($xml->Valute)) {
        return FALSE;
      }

      $currIds = $this->database->select('puls_currency', 'c')
        ->fields('c', ['iso_code', 'id'])
        ->execute()
        ->fetchAllKeyed();

      $saved = 0;
      foreach ($xml->Valute as $valute) {
        $charCode = strtoupper(trim((string) $valute->CharCode));
        if (!isset($currIds[$charCode])) {
          continue;
        }
        $vunit = (string) ($valute->VunitRate ?? '');
        if ($vunit !== '') {
          $rate = (float) str_replace(',', '.', $vunit);
        }
        else {
          $nominal = max(1, (int) $valute->Nominal);
          $val = (float) str_replace(',', '.', (string) $valute->Value);
          $rate = $val / $nominal;
        }
        if ($rate <= 0) {
          continue;
        }

        $this->database->merge('puls_currency_rate')
          ->keys(['rate_date' => $date, 'currency_id' => (int) $currIds[$charCode]])
          ->fields(['rate' => number_format($rate, 6, '.', '')])
          ->execute();
        $saved++;
      }

      return $saved > 0;
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

}
