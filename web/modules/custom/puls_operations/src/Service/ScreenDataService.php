<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\puls_core\Service\PulsContextService;
use Drupal\puls_storage\Repository\CompanyRepository;
use Drupal\puls_widgets\Chart\EChartsBuilder;
use GuzzleHttp\ClientInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис данных для инфоэкранов /sc/prod и /sc/sm">
// Назначение:
//   - getProductionScreenData(): получает живую сменную сводку производства Агрохимикат из 1С
//     по протоколу HMAC-SHA256 (x-signature / x-timestamp) с автоматическим кэшированием в State
//     и резервом из puls_kpi_metric при отсутствии сети;
//   - getSmolaScreenData(): собирает высококонтрастный срез по ООО «Смола» (KPI-плитки, 3 графика
//     ECharts по категориям Производство/Продажи/ДС и сводную таблицу).
//</editor-fold>

/**
 * Поставщик данных для полноэкранных ТВ-панелей.
 */
final class ScreenDataService {

  private const ONE_C_URL_TEMPLATE = 'https://1crm.kccc.ru/AH_SPS/hs/scrum_production_screen/getdata/%s';
  private const STATE_PROD_CACHE = 'puls_operations.screen_prod_cache';

  private const MONTHS_NOM = [
    1 => 'Январь', 2 => 'Февраль', 3 => 'Март', 4 => 'Апрель',
    5 => 'Май', 6 => 'Июнь', 7 => 'Июль', 8 => 'Август',
    9 => 'Сентябрь', 10 => 'Октябрь', 11 => 'Ноябрь', 12 => 'Декабрь',
  ];

  private const MONTHS_GEN = [
    1 => 'января', 2 => 'февраля', 3 => 'марта', 4 => 'апреля',
    5 => 'мая', 6 => 'июня', 7 => 'июля', 8 => 'августа',
    9 => 'сентября', 10 => 'октября', 11 => 'ноября', 12 => 'декабря',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly CompanyRepository $companyRepository,
    private readonly PulsContextService $contextService,
    private readonly EChartsBuilder $chartsBuilder,
    private readonly ClientInterface $httpClient,
    private readonly StateInterface $state,
  ) {}

  /**
   * Получает данные табло цеха «Агрохимикат» (/sc/prod) из 1С с резервом.
   *
   * @return array<string, mixed>
   */
  public function getProductionScreenData(): array {
    $now = time();
    $yesterday = strtotime('-1 day', $now);

    $base = [
      'month_label' => (self::MONTHS_NOM[(int) date('n', $now)] ?? '') . ' ' . date('Y', $now),
      'today' => date('d.m.Y', $now),
      'yesterday' => date('d.m.Y', $yesterday),
      'current_range' => 'с 1 по ' . date('j', $yesterday) . ' ' . (self::MONTHS_GEN[(int) date('n', $yesterday)] ?? ''),
      'updated' => date('d.m.Y H:i', $now),
      'is_live' => FALSE,
      'source_label' => 'Резервные данные (нет связи с 1С)',
    ];

    $secret = (string) Settings::get('dash_1c_screen_secret', '');
    $url = sprintf(self::ONE_C_URL_TEMPLATE, date('Y_m_d', $now));

    if ($secret !== '') {
      $signature = hash_hmac('sha256', $url . $now, $secret);
      try {
        $response = $this->httpClient->request('GET', $url, [
          'timeout' => 6,
          'connect_timeout' => 3,
          'verify' => FALSE,
          'headers' => [
            'Content-Type' => 'application/json',
            'x-signature' => $signature,
            'x-timestamp' => (string) $now,
          ],
        ]);

        if ($response->getStatusCode() === 200) {
          $decoded = json_decode((string) $response->getBody(), TRUE);
          if (is_array($decoded) && !empty($decoded['load']) && is_array($decoded['load'])) {
            $raw_load = reset($decoded['load']);
            if (is_array($raw_load)) {
              $formatted = $this->formatProdLoad($raw_load);
              $this->state->set(self::STATE_PROD_CACHE, [
                'load' => $formatted,
                'updated' => $base['updated'],
                'timestamp' => $now,
              ]);

              return $base + [
                'is_live' => TRUE,
                'source_label' => 'Прямые данные 1С:ERP',
                'load' => $formatted,
              ];
            }
          }
        }
      }
      catch (\Throwable) {
        // Откатываемся на сохранённый снимок 1С или агрегат БД.
      }
    }

    $cached = $this->state->get(self::STATE_PROD_CACHE);
    if (is_array($cached) && !empty($cached['load'])) {
      return $base + [
        'updated' => (string) ($cached['updated'] ?? $base['updated']),
        'source_label' => 'Кэш последнего ответа 1С',
        'load' => $cached['load'],
      ];
    }

    return $base + [
      'source_label' => 'Сводка портала Puls (ожидание 1С)',
      'load' => $this->buildProdFallbackFromDb($now),
    ];
  }

  /**
   * Получает данные производственной ТВ-панели «Смола» (/sc/sm).
   *
   * @return array<string, mixed>
   */
  public function getSmolaScreenData(?int $year = NULL, ?int $month = NULL): array {
    $sm = $this->companyRepository->getByCode('sm');
    $period = $this->contextService->getActivePeriod($sm);
    $year = $year ?: (int) $period['year'];
    $month = $month ?: (int) $period['month'];
    $cid = $sm ? (int) $sm->id : 4;

    $short_months = array_values($this->contextService->getShortMonthLabels());
    $full_months = $this->contextService->getMonthLabels();

    $ship_current = $this->fetchSmolaMonthly($cid, $year, 'ship');
    $ship_prev = $this->fetchSmolaMonthly($cid, $year - 1, 'ship');
    $ship_prev2 = $this->fetchSmolaMonthly($cid, $year - 2, 'ship');
    $cash_current = $this->fetchSmolaMonthly($cid, $year, 'cash');

    $ship_m = $ship_current[$month] ?? ['plan' => 0.0, 'fact' => 0.0];
    $ship_ytd_plan = 0.0;
    $ship_ytd_fact = 0.0;
    $cash_ytd_plan = 0.0;
    $cash_ytd_fact = 0.0;
    for ($m = 1; $m <= $month; $m++) {
      $ship_ytd_plan += $ship_current[$m]['plan'];
      $ship_ytd_fact += $ship_current[$m]['fact'];
      $cash_ytd_plan += $cash_current[$m]['plan'];
      $cash_ytd_fact += $cash_current[$m]['fact'];
    }

    $ship_pct = $ship_m['plan'] > 0 ? round(($ship_m['fact'] / $ship_m['plan']) * 100, 1) : NULL;
    $ship_ytd_pct = $ship_ytd_plan > 0 ? round(($ship_ytd_fact / $ship_ytd_plan) * 100, 1) : NULL;
    $cash_m = $cash_current[$month] ?? ['plan' => 0.0, 'fact' => 0.0];
    $cash_pct = $cash_m['plan'] > 0 ? round(($cash_m['fact'] / $cash_m['plan']) * 100, 1) : NULL;

    $kpis = [
      [
        'label' => 'Отгрузка за ' . ($full_months[$month] ?? sprintf('%02d', $month)),
        'value' => $this->fmt($ship_m['fact'] / 1000000.0, 2) . ' млн ₽',
        'delta' => $ship_pct !== NULL ? 'План: ' . $this->fmt($ship_pct, 1) . '%' : 'План: —',
        'trend' => $ship_pct === NULL ? 'neutral' : ($ship_pct >= 100 ? 'up' : 'down'),
      ],
      [
        'label' => 'Отгрузка с начала ' . $year . ' г.',
        'value' => $this->fmt($ship_ytd_fact / 1000000.0, 2) . ' млн ₽',
        'delta' => $ship_ytd_pct !== NULL ? 'План YTD: ' . $this->fmt($ship_ytd_pct, 1) . '%' : 'План YTD: —',
        'trend' => $ship_ytd_pct === NULL ? 'neutral' : ($ship_ytd_pct >= 100 ? 'up' : 'down'),
      ],
      [
        'label' => 'Поступление ДС за месяц',
        'value' => $this->fmt($cash_m['fact'] / 1000000.0, 2) . ' млн ₽',
        'delta' => $cash_pct !== NULL ? 'План: ' . $this->fmt($cash_pct, 1) . '%' : 'План: —',
        'trend' => $cash_pct === NULL ? 'neutral' : ($cash_pct >= 100 ? 'up' : 'down'),
      ],
      [
        'label' => 'Поступление ДС YTD',
        'value' => $this->fmt($cash_ytd_fact / 1000000.0, 2) . ' млн ₽',
        'delta' => 'План YTD: ' . $this->fmt($cash_ytd_plan / 1000000.0, 1) . ' млн ₽',
        'trend' => $cash_ytd_fact >= $cash_ytd_plan && $cash_ytd_plan > 0 ? 'up' : 'neutral',
      ],
    ];

    $to_mln = static fn(array $series, string $key): array => array_map(
      static fn(int $m): float => round(((float) ($series[$m][$key] ?? 0.0)) / 1000000.0, 2),
      range(1, 12),
    );

    $ship_plan_mln = $to_mln($ship_current, 'plan');
    $ship_fact_mln = $to_mln($ship_current, 'fact');
    $cash_plan_mln = $to_mln($cash_current, 'plan');
    $cash_fact_mln = $to_mln($cash_current, 'fact');

    $ship_chart = $this->chartsBuilder->buildPlanFactChart([
      'labels' => $short_months,
      'plan' => $ship_plan_mln,
      'fact' => $ship_fact_mln,
      'unit' => 'млн ₽',
    ]);

    $yoy_series = [];
    foreach ([$year - 2 => $ship_prev2, $year - 1 => $ship_prev, $year => $ship_current] as $yr => $src) {
      $vals = $to_mln($src, 'fact');
      if (array_sum($vals) > 0 || $yr === $year) {
        $yoy_series[] = [
          'name' => $yr . ' г.',
          'data' => $vals,
          'primary' => $yr === $year,
          'dashed' => $yr === ($year - 2),
        ];
      }
    }
    $yoy_chart = $this->chartsBuilder->buildYoYSeasonChart([
      'labels' => $short_months,
      'series' => $yoy_series,
      'unit' => 'млн ₽',
    ]);

    $cash_chart = $this->chartsBuilder->buildPlanFactChart([
      'labels' => $short_months,
      'plan' => $cash_plan_mln,
      'fact' => $cash_fact_mln,
      'unit' => 'млн ₽',
    ]);

    $rows = [];
    for ($m = 1; $m <= 12; $m++) {
      $idx = $m - 1;
      $sp = $ship_plan_mln[$idx];
      $sf = $ship_fact_mln[$idx];
      $cp = $cash_plan_mln[$idx];
      $cf = $cash_fact_mln[$idx];
      $rows[] = [
        'month' => $full_months[$m] ?? (string) $m,
        'ship_plan' => $this->fmt($sp, 2),
        'ship_fact' => $this->fmt($sf, 2),
        'ship_pct' => $sp > 0 ? $this->fmt(($sf / $sp) * 100, 1) . '%' : '—',
        'cash_plan' => $this->fmt($cp, 2),
        'cash_fact' => $this->fmt($cf, 2),
        'is_current' => $m === $month,
      ];
    }

    return [
      'company_name' => $sm ? (string) $sm->name : 'ООО «Смола»',
      'year' => $year,
      'month' => $month,
      'period_label' => ($full_months[$month] ?? '') . ' ' . $year,
      'updated' => date('d.m.Y H:i'),
      'kpis' => $kpis,
      'charts' => [
        'ship_plan_fact' => $ship_chart,
        'ship_yoy' => $yoy_chart,
        'cash_plan_fact' => $cash_chart,
      ],
      'rows' => $rows,
    ];
  }

  /**
   * Загружает помесячный план/факт отгрузки или ДС для Смолы.
   *
   * @return array<int, array{plan: float, fact: float}>
   */
  private function fetchSmolaMonthly(int $cid, int $year, string $type): array {
    $series = [];
    for ($m = 1; $m <= 12; $m++) {
      $series[$m] = ['plan' => 0.0, 'fact' => 0.0];
    }

    $from = sprintf('%04d-01-01', $year);
    $to = sprintf('%04d-12-31', $year);

    if ($type === 'ship') {
      $sql = "SELECT MONTH(record_date) AS m, record_type, SUM(amount) AS total
              FROM {puls_trade_production}
              WHERE company_id = :cid AND domain = 'ship' AND source_system = 'buh'
                AND record_type IN ('plan', 'fact') AND record_date BETWEEN :d_from AND :d_to
              GROUP BY MONTH(record_date), record_type";
    }
    else {
      $sql = "SELECT MONTH(record_date) AS m, record_type, SUM(amount) AS total
              FROM {puls_cash_flow}
              WHERE company_id = :cid AND flow_dir = 'in'
                AND record_type IN ('plan', 'fact') AND record_date BETWEEN :d_from AND :d_to
              GROUP BY MONTH(record_date), record_type";
    }

    foreach ($this->database->query($sql, [':cid' => $cid, ':d_from' => $from, ':d_to' => $to]) as $r) {
      $m = (int) $r->m;
      $rt = (string) $r->record_type;
      if ($m >= 1 && $m <= 12 && ($rt === 'plan' || $rt === 'fact')) {
        $series[$m][$rt] = (float) $r->total;
      }
    }

    return $series;
  }

  /**
   * Форматирует значения ответа 1С для экрана /sc/prod.
   *
   * @return array<string, string|float>
   */
  private function formatProdLoad(array $raw): array {
    $keys = [
      'month_plan_b', 'current_completion', 'today_plan_o',
      'current_plan_o', 'current_fact', 'current_a', 'current_b', 'current_v', 'current_g',
      'yesterday_plan_o', 'yesterday_fact', 'yesterday_completion', 'yesterday_a', 'yesterday_b', 'yesterday_v', 'yesterday_g',
    ];
    $out = [
      'completion_pct' => (float) ($raw['current_completion'] ?? 0),
    ];
    foreach ($keys as $k) {
      $val = $raw[$k] ?? NULL;
      $out[$k] = is_numeric($val) && (float) $val != 0.0 ? $this->fmt((float) $val, 0) : '—';
    }
    return $out;
  }

  /**
   * Резервные показатели из puls_kpi_metric (если нет связи с 1С и нет кэша).
   *
   * @return array<string, string|float>
   */
  private function buildProdFallbackFromDb(int $timestamp): array {
    $ah = $this->companyRepository->getByCode('ah');
    $cid = $ah ? (int) $ah->id : 3;
    $month_start = gmdate('Y-m-01', $timestamp);
    $next_month_start = gmdate('Y-m-01', (int) gmmktime(0, 0, 0, (int) gmdate('n', $timestamp) + 1, 1, (int) gmdate('Y', $timestamp)));

    $row = $this->database->query(
      "SELECT SUM(CASE WHEN record_type = 'plan' AND source_system = 'erp' THEN value_units ELSE 0 END) AS plan_val,
              SUM(CASE WHEN record_type = 'fact' AND source_system = 'manual' THEN value_units ELSE 0 END) AS fact_val
       FROM {puls_kpi_metric}
       WHERE metric_code = 'production.by_directions'
         AND company_id = :cid
         AND period_date >= :d_from
         AND period_date < :d_to",
      [':cid' => $cid, ':d_from' => $month_start, ':d_to' => $next_month_start],
    )->fetchObject();

    $plan = (float) ($row->plan_val ?? 0.0);
    $fact = (float) ($row->fact_val ?? 0.0);
    $pct = $plan > 0 ? round(($fact / $plan) * 100, 0) : 0.0;

    return [
      'completion_pct' => $pct,
      'month_plan_b' => $plan > 0 ? $this->fmt($plan, 0) : '—',
      'current_completion' => $pct > 0 ? $this->fmt($pct, 0) : '—',
      'today_plan_o' => '—',
      'current_plan_o' => $plan > 0 ? $this->fmt($plan, 0) : '—',
      'current_fact' => $fact > 0 ? $this->fmt($fact, 0) : '—',
      'current_a' => '—',
      'current_b' => '—',
      'current_v' => '—',
      'current_g' => '—',
      'yesterday_plan_o' => '—',
      'yesterday_fact' => '—',
      'yesterday_completion' => '—',
      'yesterday_a' => '—',
      'yesterday_b' => '—',
      'yesterday_v' => '—',
      'yesterday_g' => '—',
    ];
  }

  private function fmt(float $value, int $decimals): string {
    return number_format($value, $decimals, ',', ' ');
  }

}
