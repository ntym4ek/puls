<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Service;

use Drupal\Core\Database\Connection;
use Drupal\puls_widgets\Widget\DataSourceFormatter;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис данных раздела «Продажи и маржа» (/d/sales)">
// Назначение: готовит данные по 9 виджетам секции sales:
//   - sales.gk_ship: консолидированный план/факт отгрузки по предприятиям ГК (manual.gk_ship);
//   - sales.ship_yoy: помесячное сравнение отгрузки год к году (3-4 сезона);
//   - sales.ship_plan_fact: план-факт отгрузки по месяцам года;
//   - sales.revenue_structure: структура отгрузки по направлениям / видам реализации;
//   - sales.unpaid_deals: неоплаченные контракты и резервы отгрузки (ТД ERP, record_type='deal');
//   - sales.margin_analysis: наценка по контрагентам (Топ-15, ТД, Лубрикантс, ЭВА);
//   - sales.margin_clients_structure: структура общей наценки по контрагентам (круговая);
//   - sales.margin_nomenclature: наценка по номенклатуре (Топ-15, ТД, Лубрикантс, ЭВА);
//   - sales.margin_nomenclature_structure: структура общей наценки по номенклатуре (круговая).
//</editor-fold>

/**
 * Сервис аналитики продаж, выручки и маржинальности.
 */
final class SalesDataService {

  public function __construct(
    private readonly Connection $database,
    private readonly ReportQueryHelper $helper,
  ) {}

  /**
   * Собирает данные по всем разрешённым виджетам секции sales.
   *
   * @param array<int, string>|null $only_widgets
   *   Необязательный фильтр ID виджетов (для изоляции трассировки и экономии запросов).
   *
   * @return array<string, mixed>
   */
  public function buildSectionData(object $company, array $period, ?array $only_widgets = NULL): array {
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $code = (string) $company->code;
    $need = static fn(string $wid): bool => $only_widgets === NULL || in_array($wid, $only_widgets, TRUE);

    $data = [
      'company' => $company,
      'period' => $period,
    ];

    if ($code === 'gk') {
      if ($need('sales.gk_ship')) {
        $data['gk_ship'] = $this->getGkShipByEnterprise($year, $month);
      }
      return $data;
    }

    if ($need('sales.ship_yoy')) {
      $data['ship_yoy'] = $this->getShipYoY($company, $year);
    }
    if ($need('sales.ship_plan_fact')) {
      $data['ship_plan_fact'] = $this->getShipPlanFact($company, $year);
    }
    if ($need('sales.revenue_structure')) {
      $data['revenue_structure'] = $this->getRevenueStructure($company, $year, $month);
    }

    if ($code === 'td' && $need('sales.unpaid_deals')) {
      $data['unpaid_deals'] = $this->getUnpaidDeals($company, $year);
    }
    if (in_array($code, ['td', 'lb', 'ev'], TRUE)) {
      if ($need('sales.margin_analysis')) {
        $data['margin_analysis'] = $this->getMarginAnalysis($company, $year, $month);
      }
      if ($need('sales.margin_clients_structure')) {
        $data['margin_clients_structure'] = $this->getMarginClientsStructure($company, $year, $month);
      }
      if ($need('sales.margin_nomenclature')) {
        $data['margin_nomenclature'] = $this->getMarginNomenclatureAnalysis($company, $year, $month);
      }
      if ($need('sales.margin_nomenclature_structure')) {
        $data['margin_nomenclature_structure'] = $this->getMarginNomenclatureStructure($company, $year, $month);
      }
    }

    return $data;
  }

  /**
   * Сводная отгрузка и выручка по всем предприятиям Холдинга (manual.gk_ship).
   *
   * @return array<string, mixed>
   */
  public function getGkShipByEnterprise(int $year, int $month): array {
    $period_date = sprintf('%04d-%02d-01', $year, $month);
    $rows = $this->database->query(
      "SELECT COALESCE(NULLIF(m.dimension_id, 0), m.company_id) AS target_cid,
              c.code, c.short_name, m.record_type,
              SUM(m.value_money) AS total,
              MAX(CASE WHEN m.dimension_type = 'company' THEN 1 ELSE 0 END) AS is_override
       FROM {puls_kpi_metric} m
       INNER JOIN {puls_company} c ON c.id = COALESCE(NULLIF(m.dimension_id, 0), m.company_id)
       WHERE m.metric_code = 'manual.gk_ship'
         AND m.period_date = :pd
         AND m.record_type IN ('plan', 'fact')
         AND (m.dimension_type = '' OR m.dimension_type = 'company')
       GROUP BY target_cid, c.code, c.short_name, m.record_type, m.dimension_type, c.sort_order
       ORDER BY c.sort_order ASC, target_cid ASC, is_override ASC",
      [':pd' => $period_date],
    )->fetchAll();

    $by_comp = [];
    foreach ($rows as $r) {
      $cid = (int) $r->target_cid;
      if (!isset($by_comp[$cid])) {
        $by_comp[$cid] = [
          'code' => (string) $r->code,
          'short_name' => (string) $r->short_name,
          'plan' => 0.0,
          'fact' => 0.0,
        ];
      }
      $by_comp[$cid][(string) $r->record_type] = round(((float) $r->total) / 1000000.0, 2);
    }

    $data_source = $by_comp !== []
      ? DataSourceFormatter::single('manual', 'Ручной свод по предприятиям ГК')
      : NULL;

    // Если ручной срез на выбранный месяц не заполнен, строим агрегат YTD из оперативных таблиц.
    if ($by_comp === []) {
      $gk = $this->helper->getCompanyByCode('gk');
      $all = $gk ? array_merge([$gk], array_values($this->helper->getHoldingEnterprises())) : $this->helper->getHoldingEnterprises();
      $plan_sources = [];
      $fact_sources = [];
      foreach ($all as $ent) {
        $meta = $this->helper->getMonthlyShipSeriesWithMeta($ent, $year);
        $ytd = $this->helper->sumYtd($meta['series'], $month);
        if ($ytd['plan'] > 0 || $ytd['fact'] > 0) {
          $by_comp[(int) $ent->id] = [
            'code' => (string) $ent->code,
            'short_name' => (string) $ent->short_name,
            'plan' => round($ytd['plan'] / 1000000.0, 2),
            'fact' => round($ytd['fact'] / 1000000.0, 2),
          ];
          $plan_sources = array_merge($plan_sources, $meta['plan_sources']);
          $fact_sources = array_merge($fact_sources, $meta['fact_sources']);
        }
      }
      $data_source = DataSourceFormatter::planFact($plan_sources, $fact_sources)
        ?? DataSourceFormatter::single('manual', 'Ручной свод по предприятиям ГК');
    }

    $labels = [];
    $plan = [];
    $fact = [];
    foreach ($by_comp as $item) {
      $labels[] = $item['short_name'];
      $plan[] = $item['plan'];
      $fact[] = $item['fact'];
    }

    return [
      'labels' => $labels,
      'plan' => $plan,
      'fact' => $fact,
      'has_data' => $this->helper->hasNonZeroValues($plan, $fact),
      'data_source' => $data_source,
      'table' => $this->helper->buildPlanFactTable($labels, $plan, $fact, 'Предприятие', 'млн ₽'),
    ];
  }

  /**
   * Отгрузка год к году (Y-2, Y-1, Y).
   *
   * @return array<string, mixed>
   */
  public function getShipYoY(object $company, int $year): array {
    $months = $this->helper->getMonthLabels()['short'];
    $years = [$year - 2, $year - 1, $year];
    $yearly = [];
    $series = [];
    $fact_sources = [];

    foreach ($years as $yr) {
      $meta = $this->helper->getMonthlyShipSeriesWithMeta($company, $yr, ['fact']);
      $scaled = $this->helper->toScaledPair($meta['series'], 1000000.0, 2);
      if (!$this->helper->hasNonZeroValues($scaled['fact']) && $yr < $year) {
        continue;
      }
      $fact_sources = array_merge($fact_sources, $meta['fact_sources']);
      $yearly[$yr] = $scaled['fact'];
      $series[] = [
        'name' => $yr . ' г.',
        'data' => $scaled['fact'],
        'primary' => $yr === $year,
        'dashed' => $yr === ($year - 2),
      ];
    }

    $default_src = $company->code === 'td' ? 'erp' : ($company->code === 'jp' ? 'manual' : 'buh');

    return [
      'labels' => $months,
      'series' => $series,
      'has_data' => $series !== [],
      'data_source' => DataSourceFormatter::fromCodes($fact_sources ?: [$default_src], 'Факт отгрузки'),
      'table' => $this->helper->buildSeasonMatrixTable($months, $yearly, 'млн ₽'),
    ];
  }

  /**
   * План-факт отгрузки по месяцам года.
   *
   * @return array<string, mixed>
   */
  public function getShipPlanFact(object $company, int $year): array {
    $months = $this->helper->getMonthLabels()['short'];
    $meta = $this->helper->getMonthlyShipSeriesWithMeta($company, $year);
    $scaled = $this->helper->toScaledPair($meta['series'], 1000000.0, 2);
    $default_src = $company->code === 'jp' ? 'manual' : ($company->code === 'td' ? 'erp' : 'buh');

    return [
      'labels' => $months,
      'plan' => $scaled['plan'],
      'fact' => $scaled['fact'],
      'has_data' => $this->helper->hasNonZeroValues($scaled['plan'], $scaled['fact']),
      'data_source' => DataSourceFormatter::planFact($meta['plan_sources'], $meta['fact_sources'])
        ?? DataSourceFormatter::single($default_src),
      'table' => $this->helper->buildPlanFactTable($months, $scaled['plan'], $scaled['fact'], 'Месяц', 'млн ₽'),
    ];
  }

  /**
   * Структура отгрузки по направлениям или видам выручки (За период 1..month).
   *
   * @return array<string, mixed>
   */
  public function getRevenueStructure(object $company, int $year, int $month): array {
    $code = (string) $company->code;
    $from = sprintf('%04d-01-01', $year);
    $to = sprintf('%04d-%02d-31', $year, $month);
    $items = [];
    $data_source = NULL;

    // Для СТРАДЫ сначала проверяем ручную разбивку по направлениям (manual.ship_by_directions).
    if ($code === 'st') {
      $rows = $this->database->query(
        "SELECT COALESCE(d.name, CONCAT('Направление #', m.dimension_id)) AS label,
                SUM(CASE WHEN m.record_type = 'plan' THEN m.value_money ELSE 0 END) AS plan_val,
                SUM(CASE WHEN m.record_type = 'fact' THEN m.value_money ELSE 0 END) AS fact_val
         FROM {puls_kpi_metric} m
         LEFT JOIN {puls_direction} d ON d.id = m.dimension_id
         WHERE m.metric_code = 'manual.ship_by_directions'
           AND m.company_id = :cid
           AND m.period_date BETWEEN :d_from AND :d_to
         GROUP BY m.dimension_id, d.name
         ORDER BY fact_val DESC, plan_val DESC",
        [':cid' => (int) $company->id, ':d_from' => $from, ':d_to' => $to],
      )->fetchAll();

      foreach ($rows as $r) {
        $items[] = [
          'name' => (string) $r->label,
          'plan' => round(((float) $r->plan_val) / 1000000.0, 2),
          'value' => round(((float) $r->fact_val) / 1000000.0, 2),
        ];
      }
      if ($items !== []) {
        $data_source = DataSourceFormatter::single('manual', 'Ручная разбивка по направлениям');
      }
    }

    // Если по ручным направлениям пусто — смотрим выручку по видам (revenue.buh) или направлениям ERP.
    if ($items === []) {
      $rows = $this->database->query(
        "SELECT COALESCE(NULLIF(sub_key, ''), 'Основная деятельность') AS label,
                SUM(CASE WHEN record_type = 'fact' THEN value_money ELSE 0 END) AS fact_val,
                SUM(CASE WHEN record_type = 'plan' THEN value_money ELSE 0 END) AS plan_val
         FROM {puls_kpi_metric}
         WHERE metric_code = 'revenue.buh'
           AND company_id = :cid
           AND period_date BETWEEN :d_from AND :d_to
         GROUP BY COALESCE(NULLIF(sub_key, ''), 'Основная деятельность')
         ORDER BY fact_val DESC
         LIMIT 12",
        [':cid' => (int) $company->id, ':d_from' => $from, ':d_to' => $to],
      )->fetchAll();

      foreach ($rows as $r) {
        $items[] = [
          'name' => (string) $r->label,
          'plan' => round(((float) $r->plan_val) / 1000000.0, 2),
          'value' => round(((float) $r->fact_val) / 1000000.0, 2),
        ];
      }
      if ($items !== []) {
        $data_source = DataSourceFormatter::single('buh', 'Выручка по видам из 1С:Бухгалтерии');
      }
    }

    if ($items === []) {
      $src = $code === 'td' ? 'erp' : 'buh';
      $rows = $this->database->query(
        "SELECT COALESCE(d.name, 'Без направления') AS label,
                SUM(CASE WHEN p.record_type = 'plan' THEN p.amount ELSE 0 END) AS plan_val,
                SUM(CASE WHEN p.record_type = 'fact' THEN p.amount ELSE 0 END) AS fact_val,
                MAX(p.is_manual) AS has_manual,
                MIN(p.is_manual) AS min_manual
         FROM {puls_trade_production} p
         LEFT JOIN {puls_direction} d ON d.id = p.direction_id
         WHERE p.company_id = :cid
           AND p.domain = 'ship'
           AND p.source_system = :src
           AND p.record_date <> ''
           AND p.record_date BETWEEN :d_from AND :d_to
         GROUP BY p.direction_id, d.name
         ORDER BY fact_val DESC
         LIMIT 12",
        [':cid' => (int) $company->id, ':src' => $src, ':d_from' => $from, ':d_to' => $to],
      )->fetchAll();

      $found_codes = [];
      foreach ($rows as $r) {
        $items[] = [
          'name' => (string) $r->label,
          'plan' => round(((float) $r->plan_val) / 1000000.0, 2),
          'value' => round(((float) $r->fact_val) / 1000000.0, 2),
        ];
        if (!empty($r->has_manual)) {
          $found_codes[] = 'manual';
        }
        if ((int) $r->min_manual === 0) {
          $found_codes[] = $src;
        }
      }
      if ($found_codes !== []) {
        $data_source = DataSourceFormatter::fromCodes($found_codes, 'Структура выручки');
      }
    }

    if ($data_source === NULL) {
      $fallback_src = $code === 'st' ? 'manual' : ($code === 'td' ? 'erp' : 'buh');
      $data_source = DataSourceFormatter::single($fallback_src);
    }

    $labels = array_column($items, 'name');
    $plan = array_column($items, 'plan');
    $fact = array_column($items, 'value');

    return [
      'items' => array_map(
        static fn(array $i): array => ['name' => $i['name'], 'value' => $i['value']],
        $items,
      ),
      'has_data' => $this->helper->hasNonZeroValues($fact),
      'data_source' => $data_source,
      'table' => $this->helper->buildPlanFactTable($labels, $plan, $fact, 'Направление / вид', 'млн ₽'),
    ];
  }

  /**
   * Неоплаченные контракты и резервы отгрузки ТД КЧХК (record_type='deal').
   *
   * @return array<string, mixed>
   */
  public function getUnpaidDeals(object $company, int $year): array {
    $rows = $this->database->query(
      "SELECT DATE_FORMAT(record_date, '%Y-%m') AS ym,
              SUM(amount) AS total_amount,
              SUM(quantity) AS total_qty
       FROM {puls_trade_production}
       WHERE company_id = :cid
         AND domain = 'ship'
         AND record_type = 'deal'
         AND record_date >= :d_from
       GROUP BY DATE_FORMAT(record_date, '%Y-%m')
       ORDER BY ym ASC
       LIMIT 18",
      [':cid' => (int) $company->id, ':d_from' => sprintf('%04d-01-01', $year - 1)],
    )->fetchAll();

    $labels = [];
    $fact = [];
    $plan = [];
    $export_rows = [];

    foreach ($rows as $r) {
      $amt = round(((float) $r->total_amount) / 1000000.0, 2);
      $qty = round(((float) $r->total_qty) / 1000.0, 2);
      $labels[] = (string) $r->ym;
      $fact[] = $amt;
      $plan[] = 0.0;
      $export_rows[] = [
        'cells' => [
          (string) $r->ym,
          $this->helper->formatNumber($amt, 2),
          $this->helper->formatNumber($qty, 2),
        ],
        'is_group' => FALSE,
      ];
    }

    return [
      'labels' => $labels,
      'plan' => $plan,
      'fact' => $fact,
      'has_data' => $this->helper->hasNonZeroValues($fact),
      'data_source' => DataSourceFormatter::single('erp', 'Неоплаченные контракты и резервы из 1С:ERP'),
      'table' => [
        'headers' => ['Месяц отгрузки', 'Сумма контрактов, млн ₽', 'Объём, тыс. ед.'],
        'rows' => $export_rows,
      ],
    ];
  }

  /**
   * Наценка по контрагентам (Топ-15) для ТД, Лубрикантс, ЭВА.
   *
   * @return array<string, mixed>
   */
  public function getMarginAnalysis(object $company, int $year, int $month): array {
    $rows = $this->fetchMarginAggregates($company, $year, $month, 'client', 15);
    return $this->buildMarginTopReport($rows, 'client', 'Контрагент');
  }

  /**
   * Структура общей наценки по контрагентам для круговой диаграммы.
   *
   * @return array<string, mixed>
   */
  public function getMarginClientsStructure(object $company, int $year, int $month): array {
    $rows = $this->fetchMarginAggregates($company, $year, $month, 'client');
    return $this->buildMarginStructureReport($rows, 'client', 'Контрагент');
  }

  /**
   * Наценка по номенклатуре (Топ-15) для ТД, Лубрикантс, ЭВА.
   *
   * @return array<string, mixed>
   */
  public function getMarginNomenclatureAnalysis(object $company, int $year, int $month): array {
    $rows = $this->fetchMarginAggregates($company, $year, $month, 'nomenclature', 15);
    return $this->buildMarginTopReport($rows, 'nomenclature', 'Номенклатура');
  }

  /**
   * Структура общей наценки по номенклатуре для круговой диаграммы.
   *
   * @return array<string, mixed>
   */
  public function getMarginNomenclatureStructure(object $company, int $year, int $month): array {
    $rows = $this->fetchMarginAggregates($company, $year, $month, 'nomenclature');
    return $this->buildMarginStructureReport($rows, 'nomenclature', 'Номенклатура');
  }

  /**
   * Запрашивает агрегированные выручку и себестоимость по контрагентам или номенклатуре.
   *
   * @return array<int, object>
   */
  private function fetchMarginAggregates(object $company, int $year, int $month, string $dimension, ?int $limit = NULL): array {
    $from = sprintf('%04d-01-01', $year);
    $to = sprintf('%04d-%02d-31', $year, $month);

    if ($dimension === 'nomenclature') {
      $select_label = "COALESCE(NULLIF(TRIM(n.name), ''), 'Без номенклатуры') AS item_name";
      $join = 'LEFT JOIN {puls_nomenclature} n ON n.id = p.nom_id';
      $group_by = 'p.nom_id, n.name';
    }
    else {
      $select_label = "COALESCE(NULLIF(TRIM(c.name), ''), 'Прочие контрагенты') AS item_name";
      $join = 'LEFT JOIN {puls_client} c ON c.id = p.client_id';
      $group_by = 'p.client_id, c.name';
    }

    $sql = "SELECT {$select_label},
                   SUM(p.amount) AS rev,
                   SUM(p.net_cost) AS cost
            FROM {puls_trade_production} p
            {$join}
            WHERE p.company_id = :cid
              AND p.domain = 'ship'
              AND p.source_system = 'erp'
              AND p.record_type = 'fact'
              AND p.record_date BETWEEN :d_from AND :d_to
              AND p.net_cost > 0
            GROUP BY {$group_by}
            HAVING SUM(p.amount) > 0
            ORDER BY (SUM(p.amount) - SUM(p.net_cost)) DESC";

    $args = [':cid' => (int) $company->id, ':d_from' => $from, ':d_to' => $to];

    return $limit !== NULL
      ? $this->database->queryRange($sql, 0, $limit, $args)->fetchAll()
      : $this->database->query($sql, $args)->fetchAll();
  }

  /**
   * Формирует горизонтальный рейтинг Топ-15 по наценке и таблицу расшифровки.
   *
   * @param array<int, object> $rows
   *
   * @return array<string, mixed>
   */
  private function buildMarginTopReport(array $rows, string $dimension, string $col_title): array {
    $labels = [];
    $values = [];
    $table_rows = [];

    foreach ($rows as $r) {
      $rev = (float) $r->rev;
      $cost = (float) $r->cost;
      $margin = $rev - $cost;
      $markup = $cost > 0.0001 ? round(($margin / $cost) * 100, 1) : 0.0;
      $full_name = (string) $r->item_name;

      $labels[] = $this->formatMarginLabel($full_name, $dimension);
      $values[] = $markup;
      $table_rows[] = [
        'cells' => [
          $full_name,
          $this->helper->formatNumber($rev / 1000000.0, 2),
          $this->helper->formatNumber($cost / 1000000.0, 2),
          $this->helper->formatNumber($margin / 1000000.0, 2),
          $this->helper->formatNumber($markup, 1) . '%',
        ],
        'is_group' => FALSE,
      ];
    }

    return [
      'labels' => $labels,
      'values' => $values,
      'has_data' => $rows !== [],
      'data_source' => DataSourceFormatter::single('erp', 'Реализации и себестоимость из 1С:ERP'),
      'table' => [
        'headers' => [$col_title, 'Выручка, млн ₽', 'Себестоимость, млн ₽', 'Валовая маржа, млн ₽', 'Наценка, %'],
        'rows' => $table_rows,
      ],
    ];
  }

  /**
   * Формирует структуру общей наценки для круговой диаграммы (свёртка < 1% в «Прочие»).
   *
   * @param array<int, object> $rows
   *
   * @return array<string, mixed>
   */
  private function buildMarginStructureReport(array $rows, string $dimension, string $col_title): array {
    $total_rev = 0.0;
    $total_cost = 0.0;
    foreach ($rows as $r) {
      $total_rev += (float) $r->rev;
      $total_cost += (float) $r->cost;
    }
    $total_margin = $total_rev - $total_cost;

    $items = [];
    $table_rows = [];
    $has_other = FALSE;
    $other_rev = 0.0;
    $other_cost = 0.0;

    foreach ($rows as $r) {
      $rev = (float) $r->rev;
      $cost = (float) $r->cost;
      $margin = $rev - $cost;
      $share = $total_margin > 0.0001 ? ($margin / $total_margin) * 100 : 0.0;

      if ($margin <= 0 || $share < 1.0) {
        $has_other = TRUE;
        $other_rev += $rev;
        $other_cost += $cost;
        continue;
      }

      $markup = $cost > 0.0001 ? round(($margin / $cost) * 100, 1) : 0.0;
      $full_name = (string) $r->item_name;
      $short_name = $this->formatMarginLabel($full_name, $dimension);

      $items[] = [
        'name' => $short_name,
        'value' => round($margin / 1000000.0, 2),
        'tooltip' => [
          'formatter' => $this->formatMarginPieTooltip($full_name, $rev, $cost, $margin, $markup, $share),
        ],
      ];
      $table_rows[] = [
        'cells' => [
          $full_name,
          $this->helper->formatNumber($rev / 1000000.0, 2),
          $this->helper->formatNumber($cost / 1000000.0, 2),
          $this->helper->formatNumber($margin / 1000000.0, 2),
          $this->helper->formatNumber($markup, 1) . '%',
          $this->helper->formatNumber($share, 1) . '%',
        ],
        'is_group' => FALSE,
      ];
    }

    if ($has_other) {
      $other_margin = $other_rev - $other_cost;
      $other_markup = $other_cost > 0.0001 ? round(($other_margin / $other_cost) * 100, 1) : 0.0;
      $other_share = $total_margin > 0.0001 ? ($other_margin / $total_margin) * 100 : 0.0;

      if ($other_margin > 0.0001) {
        $items[] = [
          'name' => 'Прочие',
          'value' => round($other_margin / 1000000.0, 2),
          'tooltip' => [
            'formatter' => $this->formatMarginPieTooltip('Прочие', $other_rev, $other_cost, $other_margin, $other_markup, $other_share),
          ],
        ];
      }
      $table_rows[] = [
        'cells' => [
          'Прочие',
          $this->helper->formatNumber($other_rev / 1000000.0, 2),
          $this->helper->formatNumber($other_cost / 1000000.0, 2),
          $this->helper->formatNumber($other_margin / 1000000.0, 2),
          $this->helper->formatNumber($other_markup, 1) . '%',
          $this->helper->formatNumber($other_share, 1) . '%',
        ],
        'is_group' => FALSE,
      ];
    }

    if ($rows !== []) {
      $total_markup = $total_cost > 0.0001 ? round(($total_margin / $total_cost) * 100, 1) : 0.0;
      $table_rows[] = [
        'cells' => [
          'Итого',
          $this->helper->formatNumber($total_rev / 1000000.0, 2),
          $this->helper->formatNumber($total_cost / 1000000.0, 2),
          $this->helper->formatNumber($total_margin / 1000000.0, 2),
          $this->helper->formatNumber($total_markup, 1) . '%',
          $total_margin > 0.0001 ? '100,0%' : '—',
        ],
        'is_group' => TRUE,
        'style' => 'bold',
      ];
    }

    return [
      'items' => $items,
      'has_data' => $items !== [],
      'data_source' => DataSourceFormatter::single('erp', 'Реализации и себестоимость из 1С:ERP'),
      'table' => [
        'headers' => [$col_title, 'Выручка, млн ₽', 'Себестоимость, млн ₽', 'Наценка, млн ₽', 'Наценка, %', 'Доля в наценке, %'],
        'rows' => $table_rows,
      ],
    ];
  }

  /**
   * Нормализует подпись контрагента или номенклатуры для отображения на графике.
   */
  private function formatMarginLabel(string $name, string $dimension): string {
    if ($dimension === 'client') {
      return $this->helper->shortenOrganizationName($name);
    }
    return preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);
  }

  /**
   * Формирует HTML-тултип сектора круговой диаграммы наценки.
   */
  private function formatMarginPieTooltip(
    string $full_name,
    float $rev,
    float $cost,
    float $margin,
    float $markup,
    float $share,
  ): string {
    $escaped_name = htmlspecialchars($full_name, ENT_QUOTES, 'UTF-8');
    return '<div style="min-width:220px">'
      . '<div style="font-weight:700;margin-bottom:4px">' . $escaped_name . '</div>'
      . '<div>Выручка: <b>' . $this->helper->formatNumber($rev / 1000000.0, 2) . ' млн ₽</b></div>'
      . '<div>Себестоимость: <b>' . $this->helper->formatNumber($cost / 1000000.0, 2) . ' млн ₽</b></div>'
      . '<div>Наценка: <b>' . $this->helper->formatNumber($margin / 1000000.0, 2) . ' млн ₽</b></div>'
      . '<div>Наценка, %: <b>' . $this->helper->formatNumber($markup, 1) . '%</b></div>'
      . '<div>Доля в общей наценке: <b>' . $this->helper->formatNumber($share, 1) . '%</b></div>'
      . '</div>';
  }

}
