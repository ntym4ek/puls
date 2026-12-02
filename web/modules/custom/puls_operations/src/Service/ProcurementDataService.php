<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Service;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис расчёта цен производителей КНР с пересчётом валют">
// Назначение: рассчитывает динамику стоимости препаратов с учётом доставки по КНР ($),
// таможенной пошлины (%), доставки по РФ (₽) и НДС 20% по точной формуле legacy dep_4:
// ((price * rate_CNY + delivery_china * rate_USD) * (1 + customs_tax/100) + delivery_russia) * 1.2,
// а также добавляет прогнозную точку «Сегодня» на актуальных курсах ЦБ РФ.
//</editor-fold>

/**
 * Сервис данных раздела «Закупки и ВЭД» (/d/procurement).
 */
final class ProcurementDataService {

  public function __construct(
    private readonly Connection $database,
    private readonly CbrRateService $rateService,
  ) {}

  /**
   * Возвращает список номенклатур, по которым есть данные цен в puls_analog_price.
   *
   * @return array<int, array{id: int, name: string, artikul: string}>
   */
  public function getAvailableNomenclatures(): array {
    $rows = $this->database->query(
      'SELECT DISTINCT n.id, n.name, n.artikul
       FROM {puls_analog_price} p
       INNER JOIN {puls_nomenclature} n ON n.id = p.nom_id
       ORDER BY n.name ASC'
    )->fetchAll();

    return array_map(static fn(object $r): array => [
      'id' => (int) $r->id,
      'name' => trim((string) $r->name),
      'artikul' => trim((string) $r->artikul),
    ], $rows);
  }

  /**
   * Формирует полный расчёт динамики цен и детализацию слагаемых.
   *
   * @return array<string, mixed>
   */
  public function getPriceAnalysis(?int $nomId, string $currencyCode = 'RUB'): array {
    $noms = $this->getAvailableNomenclatures();
    if ($noms === []) {
      return [
        'has_data' => FALSE,
        'nomenclatures' => [],
        'selected_nom' => NULL,
        'currency' => 'RUB',
        'points' => [],
        'chart' => ['labels' => [], 'series' => []],
        'today_rates' => ['rates' => ['RUB' => 1.0, 'CNY' => 0.0, 'USD' => 0.0], 'actual_date' => date('Y-m-d'), 'from_cbr' => FALSE, 'is_fallback' => FALSE],
        'kpis' => [],
      ];
    }

    $currency = in_array(strtoupper($currencyCode), ['RUB', 'CNY', 'USD'], TRUE)
      ? strtoupper($currencyCode)
      : 'RUB';

    $selectedNom = NULL;
    foreach ($noms as $item) {
      if ($nomId !== NULL && $item['id'] === $nomId) {
        $selectedNom = $item;
        break;
      }
    }
    $selectedNom ??= $noms[0];

    $records = $this->database->query(
      'SELECT id, doc_1c_id, record_date, manufacturer, price, delivery_china, customs_tax, delivery_russia
       FROM {puls_analog_price}
       WHERE nom_id = :nid
       ORDER BY record_date ASC, id ASC',
      [':nid' => $selectedNom['id']]
    )->fetchAll();

    $points = [];
    $chartLabels = [];
    $chartValues = [];
    $minPrice = NULL;
    $maxPrice = NULL;
    $lastRecord = NULL;

    foreach ($records as $rec) {
      $lastRecord = $rec;
      $date = (string) $rec->record_date;
      $rateInfo = $this->rateService->getRatesForDate($date, FALSE);
      $rates = $rateInfo['rates'];
      $calculated = $this->calculatePrice($rec, $rates, $currency);

      $point = [
        'date' => $date,
        'date_formatted' => date('d.m.Y', strtotime($date)),
        'manufacturer' => trim((string) $rec->manufacturer),
        'price_cny' => (float) $rec->price,
        'delivery_china_usd' => (float) $rec->delivery_china,
        'customs_tax' => (float) $rec->customs_tax,
        'delivery_russia_rub' => (float) $rec->delivery_russia,
        'rate_cny' => $rates['CNY'] ?? 0.0,
        'rate_usd' => $rates['USD'] ?? 0.0,
        'price_rub' => $calculated['price_rub'],
        'price_currency' => $calculated['price_currency'],
        'is_today_projection' => FALSE,
      ];
      $points[] = $point;
      $chartLabels[] = $point['date_formatted'];
      $chartValues[] = round($calculated['price_currency'], 2);

      $minPrice = $minPrice === NULL ? $calculated['price_currency'] : min($minPrice, $calculated['price_currency']);
      $maxPrice = $maxPrice === NULL ? $calculated['price_currency'] : max($maxPrice, $calculated['price_currency']);
    }

    // Расчётная точка «Сегодня» на основе последней цены КНР и актуального курса на сегодня.
    $todayIso = date('Y-m-d');
    $todayRatesInfo = $this->rateService->getRatesForDate($todayIso, TRUE);
    $todayCalc = NULL;
    if ($lastRecord !== NULL) {
      $todayCalc = $this->calculatePrice($lastRecord, $todayRatesInfo['rates'], $currency);
      $todayPoint = [
        'date' => $todayIso,
        'date_formatted' => date('d.m.Y') . ' (сегодня)',
        'manufacturer' => trim((string) $lastRecord->manufacturer) . ' (пересчёт по текущему курсу)',
        'price_cny' => (float) $lastRecord->price,
        'delivery_china_usd' => (float) $lastRecord->delivery_china,
        'customs_tax' => (float) $lastRecord->customs_tax,
        'delivery_russia_rub' => (float) $lastRecord->delivery_russia,
        'rate_cny' => $todayRatesInfo['rates']['CNY'] ?? 0.0,
        'rate_usd' => $todayRatesInfo['rates']['USD'] ?? 0.0,
        'price_rub' => $todayCalc['price_rub'],
        'price_currency' => $todayCalc['price_currency'],
        'is_today_projection' => TRUE,
      ];
      $points[] = $todayPoint;
      $chartLabels[] = 'Сегодня (' . date('d.m') . ')';
      $chartValues[] = round($todayCalc['price_currency'], 2);
    }

    $lastFact = count($points) >= 2 ? $points[count($points) - 2] : ($points[0] ?? NULL);

    return [
      'has_data' => $points !== [],
      'nomenclatures' => $noms,
      'selected_nom' => $selectedNom,
      'currency' => $currency,
      'points' => $points,
      'chart' => [
        'labels' => $chartLabels,
        'series' => [
          [
            'name' => 'Расчётная стоимость (' . $currency . ')',
            'data' => $chartValues,
            'color' => '#2563eb',
          ],
        ],
        'unit' => $currency,
      ],
      'today_rates' => $todayRatesInfo,
      'kpis' => [
        'last_fact_price' => $lastFact ? $lastFact['price_currency'] : 0.0,
        'last_fact_date' => $lastFact ? $lastFact['date_formatted'] : '—',
        'today_price' => $todayCalc ? $todayCalc['price_currency'] : 0.0,
        'min_price' => $minPrice ?? 0.0,
        'max_price' => $maxPrice ?? 0.0,
        'records_count' => count($records),
      ],
    ];
  }

  /**
   * Точная формула расчёта из legacy sec_dep_4/dep_4.module.
   *
   * @param array<string, float> $rates
   *
   * @return array{price_rub: float, price_currency: float}
   */
  private function calculatePrice(object $rec, array $rates, string $targetCurrency): array {
    $rateCny = (float) ($rates['CNY'] ?? 0.0);
    $rateUsd = (float) ($rates['USD'] ?? 0.0);
    $priceCny = (float) $rec->price;
    $delivChina = (float) $rec->delivery_china;
    $taxPct = (float) $rec->customs_tax;
    $delivRus = (float) $rec->delivery_russia;

    $priceRub = (($priceCny * $rateCny + $delivChina * $rateUsd) * (1.0 + $taxPct / 100.0) + $delivRus) * 1.2;
    $div = (float) ($rates[$targetCurrency] ?? 1.0);
    $converted = $div > 0 ? ($priceRub / $div) : 0.0;

    return [
      'price_rub' => round($priceRub, 2),
      'price_currency' => round($converted, 2),
    ];
  }

}
