<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Service;

use Drupal\Core\Database\Connection;
use Drupal\puls_widgets\Widget\DataSourceFormatter;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис данных раздела «Производство» (/d/production)">
// Назначение: формирует данные для виджетов производства:
//   - production.daily_output: посуточный выпуск (ah/sm);
//   - production.plan_fact: план-факт выпуска продукции за год (пульс производства);
//   - production.by_directions: динамика выпуска по направлениям (production.by_directions: план ERP + факт ручной);
//   - production.by_clients: план-факт производства и услуг по заказчикам (ah prod_client, в т.ч. для ГК).
//</editor-fold>

/**
 * Сервис производственных показателей.
 */
final class ProductionDataService {

  public function __construct(
    private readonly Connection $database,
    private readonly ReportQueryHelper $helper,
  ) {}

  /**
   * Собирает данные по производству для компании и периода.
   *
   * @param array<int, string>|null $only_widgets
   *   Необязательный фильтр ID виджетов.
   *
   * @return array<string, mixed>
   */
  public function buildSectionData(object $company, array $period, ?array $only_widgets = NULL): array {
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $code = (string) $company->code;
    $need = static fn(string $wid): bool => $only_widgets === NULL || in_array($wid, $only_widgets, TRUE);

    // Для Холдинга (gk) производственный блок агрегируется по производственным заводам (база Агрохимикат).
    $ah = $this->helper->getCompanyByCode('ah');
    $target = $code === 'gk' && $ah ? $ah : $company;

    return [
      'company' => $company,
      'target_company' => $target,
      'period' => $period,
      'daily_output' => in_array($code, ['ah', 'sm'], TRUE) && $need('production.daily_output')
        ? $this->getDailyOutput($company, $year, $month)
        : NULL,
      'plan_fact' => $code !== 'gk' && $need('production.plan_fact')
        ? $this->getProductionPlanFact($company, $year)
        : NULL,
      'by_directions' => in_array($code, ['gk', 'ah', 'sm'], TRUE) && $need('production.by_directions')
        ? $this->getProductionByDirections($target, $year, $month)
        : NULL,
      'by_clients' => in_array($code, ['gk', 'ah'], TRUE) && $need('production.by_clients')
        ? $this->getProductionByClients($target, $year, $month)
        : NULL,
    ];
  }

  /**
   * Посуточный выпуск продукции за месяц (или по ручному/ERP факту).
   *
   * @return array<string, mixed>
   */
  public function getDailyOutput(object $company, int $year, int $month): array {
    $from = sprintf('%04d-%02d-01', $year, $month);
    $to = sprintf('%04d-%02d-31', $year, $month);

    $rows = $this->database->query(
      "SELECT DAY(record_date) AS d, source_system, is_manual,
              SUM(CASE WHEN record_type = 'plan' THEN quantity ELSE 0 END) AS plan_qty,
              SUM(CASE WHEN record_type = 'fact' THEN quantity ELSE 0 END) AS fact_qty
       FROM {puls_trade_production}
       WHERE company_id = :cid
         AND domain IN ('prod', 'prod_client')
         AND record_date <> ''
         AND record_date BETWEEN :d_from AND :d_to
       GROUP BY DAY(record_date), source_system, is_manual
       ORDER BY d ASC",
      [':cid' => (int) $company->id, ':d_from' => $from, ':d_to' => $to],
    )->fetchAll();

    // Для Агрохимиката, если посуточных данных ERP в prod нет — берём динамику месяца по направлениям.
    if ($rows === []) {
      $dir = $this->getProductionByDirections($company, $year, $month);
      $labels = array_column($dir['table']['rows'] ?? [], 'label');
      $labels = array_filter($labels, static fn(string $l): bool => $l !== 'Итого');
      $plan = [];
      $fact = [];
      foreach ($dir['table']['rows'] ?? [] as $r) {
        if (!empty($r['is_total'])) {
          continue;
        }
        $plan[] = (float) ($r['plan'] ?? 0.0);
        $fact[] = (float) ($r['fact'] ?? 0.0);
      }
      return [
        'labels' => array_values($labels),
        'plan' => $plan,
        'fact' => $fact,
        'unit' => 'тыс. ед.',
        'has_data' => $this->helper->hasNonZeroValues($plan, $fact),
        'data_source' => $dir['data_source'],
        'table' => $this->helper->buildPlanFactTable(array_values($labels), $plan, $fact, 'Направление цеха', 'тыс. ед.'),
      ];
    }

    $days_in_month = (int) date('t', strtotime($from));
    $raw_by_day = [];
    $plan_sources = [];
    $fact_sources = [];
    foreach ($rows as $r) {
      $d = (int) $r->d;
      $pq = (float) $r->plan_qty;
      $fq = (float) $r->fact_qty;
      $origin = !empty($r->is_manual) ? 'manual' : (string) $r->source_system;

      $raw_by_day[$d]['plan'] = ($raw_by_day[$d]['plan'] ?? 0.0) + $pq;
      $raw_by_day[$d]['fact'] = ($raw_by_day[$d]['fact'] ?? 0.0) + $fq;
      if (abs($pq) > 0.0001) {
        $plan_sources[$origin] = TRUE;
      }
      if (abs($fq) > 0.0001) {
        $fact_sources[$origin] = TRUE;
      }
    }

    $labels = [];
    $plan = [];
    $fact = [];
    for ($d = 1; $d <= $days_in_month; $d++) {
      $labels[] = (string) $d;
      $plan[] = round(((float) ($raw_by_day[$d]['plan'] ?? 0.0)) / 1000.0, 2);
      $fact[] = round(((float) ($raw_by_day[$d]['fact'] ?? 0.0)) / 1000.0, 2);
    }

    return [
      'labels' => $labels,
      'plan' => $plan,
      'fact' => $fact,
      'unit' => 'тыс. ед.',
      'has_data' => $this->helper->hasNonZeroValues($plan, $fact),
      'data_source' => DataSourceFormatter::planFact(array_keys($plan_sources), array_keys($fact_sources))
        ?? DataSourceFormatter::single('erp'),
      'table' => $this->helper->buildPlanFactTable($labels, $plan, $fact, 'День месяца', 'тыс. ед.'),
    ];
  }

  /**
   * План-факт производства продукции по месяцам года.
   *
   * @return array<string, mixed>
   */
  public function getProductionPlanFact(object $company, int $year): array {
    $months = $this->helper->getMonthLabels()['short'];
    $from = sprintf('%04d-01-01', $year);
    $to = sprintf('%04d-12-31', $year);
    $code = (string) $company->code;

    // 1. Для Агрохимиката пробуем ручные направления, иначе prod_client; для остальных — domain='prod'.
    $domain = $code === 'ah' ? 'prod_client' : 'prod';
    $rows = $this->database->query(
      "SELECT MONTH(record_date) AS m, source_system, is_manual,
              SUM(CASE WHEN record_type = 'plan' THEN quantity ELSE 0 END) AS plan_qty,
              SUM(CASE WHEN record_type = 'fact' THEN quantity ELSE 0 END) AS fact_qty
       FROM {puls_trade_production}
       WHERE company_id = :cid
         AND domain = :dom
         AND record_date <> ''
         AND record_date BETWEEN :d_from AND :d_to
       GROUP BY MONTH(record_date), source_system, is_manual",
      [':cid' => (int) $company->id, ':dom' => $domain, ':d_from' => $from, ':d_to' => $to],
    )->fetchAll();

    $raw_series = [];
    for ($m = 1; $m <= 12; $m++) {
      $raw_series[$m] = ['plan' => 0.0, 'fact' => 0.0];
    }
    $plan_sources = [];
    $fact_sources = [];
    foreach ($rows as $r) {
      $m = (int) $r->m;
      if ($m < 1 || $m > 12) {
        continue;
      }
      $pq = (float) $r->plan_qty;
      $fq = (float) $r->fact_qty;
      $origin = !empty($r->is_manual) ? 'manual' : (string) $r->source_system;

      $raw_series[$m]['plan'] += $pq;
      $raw_series[$m]['fact'] += $fq;
      if (abs($pq) > 0.0001) {
        $plan_sources[$origin] = TRUE;
      }
      if (abs($fq) > 0.0001) {
        $fact_sources[$origin] = TRUE;
      }
    }

    $plan = [];
    $fact = [];
    foreach ($raw_series as $pair) {
      $plan[] = round($pair['plan'] / 1000.0, 2);
      $fact[] = round($pair['fact'] / 1000.0, 2);
    }

    // Если в trade_production нет данных (например ТД или СМ) — пробуем puls_kpi_metric.
    if (!$this->helper->hasNonZeroValues($plan, $fact)) {
      $kpi = $this->helper->getKpiMonthlySeries('manual.production_plan_fact', (int) $company->id, $year, 'value_units');
      $scaled = $this->helper->toScaledPair($kpi, 1000.0, 2);
      $plan = $scaled['plan'];
      $fact = $scaled['fact'];
      $data_source = $this->helper->hasNonZeroValues($plan, $fact)
        ? DataSourceFormatter::single('manual', 'Ручной ввод / загрузка из Excel')
        : DataSourceFormatter::single('erp');
    }
    else {
      $data_source = DataSourceFormatter::planFact(array_keys($plan_sources), array_keys($fact_sources))
        ?? DataSourceFormatter::single('erp');
    }

    return [
      'labels' => $months,
      'plan' => $plan,
      'fact' => $fact,
      'has_data' => $this->helper->hasNonZeroValues($plan, $fact),
      'data_source' => $data_source,
      'table' => $this->helper->buildPlanFactTable($months, $plan, $fact, 'Месяц', 'тыс. ед.'),
    ];
  }

  /**
   * Выпуск продукции по направлениям (production.by_directions: план из ERP, факт ручной).
   *
   * @return array<string, mixed>
   */
  public function getProductionByDirections(object $company, int $year, int $month): array {
    $from = sprintf('%04d-01-01', $year);
    $to = sprintf('%04d-%02d-31', $year, $month);

    $rows = $this->database->query(
      "SELECT COALESCE(d.name, CONCAT('Направление #', m.dimension_id)) AS label,
              SUM(CASE WHEN m.record_type = 'plan' AND m.source_system = 'erp' THEN m.value_units ELSE 0 END) AS plan_val,
              SUM(CASE WHEN m.record_type = 'fact' AND m.source_system = 'manual' THEN m.value_units ELSE 0 END) AS fact_val
       FROM {puls_kpi_metric} m
       LEFT JOIN {puls_direction} d ON d.id = m.dimension_id
       WHERE m.metric_code = 'production.by_directions'
         AND m.company_id = :cid
         AND m.period_date BETWEEN :d_from AND :d_to
       GROUP BY m.dimension_id, d.name
       ORDER BY fact_val DESC, plan_val DESC",
      [':cid' => (int) $company->id, ':d_from' => $from, ':d_to' => $to],
    )->fetchAll();

    $items = [];
    $labels = [];
    $plan = [];
    $fact = [];
    foreach ($rows as $r) {
      $p = round(((float) $r->plan_val) / 1000.0, 2);
      $f = round(((float) $r->fact_val) / 1000.0, 2);
      $name = (string) $r->label;
      $labels[] = $name;
      $plan[] = $p;
      $fact[] = $f;
      $items[] = ['name' => $name, 'value' => $f > 0 ? $f : $p];
    }

    return [
      'items' => $items,
      'has_data' => $this->helper->hasNonZeroValues($plan, $fact),
      'data_source' => DataSourceFormatter::planFact(['erp'], ['manual']),
      'table' => $this->helper->buildPlanFactTable($labels, $plan, $fact, 'Направление', 'тыс. ед.'),
    ];
  }

  /**
   * План-факт производства и услуг по заказчикам (Агрохимикат prod_client).
   *
   * @return array<string, mixed>
   */
  public function getProductionByClients(object $company, int $year, int $month): array {
    $from = sprintf('%04d-01-01', $year);
    $to = sprintf('%04d-%02d-31', $year, $month);

    $rows = $this->database->query(
      "SELECT COALESCE(c.name, 'Без заказчика') AS client_name,
              SUM(CASE WHEN p.record_type = 'plan' THEN p.quantity ELSE 0 END) AS plan_qty,
              SUM(CASE WHEN p.record_type = 'fact' THEN p.quantity ELSE 0 END) AS fact_qty
       FROM {puls_trade_production} p
       LEFT JOIN {puls_client} c ON c.id = p.client_id
       WHERE p.company_id = :cid
         AND p.domain = 'prod_client'
         AND p.record_date <> ''
         AND p.record_date BETWEEN :d_from AND :d_to
       GROUP BY p.client_id, c.name
       ORDER BY fact_qty DESC, plan_qty DESC
       LIMIT 15",
      [':cid' => (int) $company->id, ':d_from' => $from, ':d_to' => $to],
    )->fetchAll();

    $labels = [];
    $values = [];
    $plan = [];
    $fact = [];
    foreach ($rows as $r) {
      $p = round(((float) $r->plan_qty) / 1000.0, 2);
      $f = round(((float) $r->fact_qty) / 1000.0, 2);
      $name = $this->helper->shortenOrganizationName((string) $r->client_name);
      $labels[] = $name;
      $values[] = $f;
      $plan[] = $p;
      $fact[] = $f;
    }

    return [
      'labels' => $labels,
      'values' => $values,
      'has_data' => $this->helper->hasNonZeroValues($plan, $fact),
      'data_source' => DataSourceFormatter::single('erp', 'План и факт выпуска по заказчикам из 1С:ERP'),
      'table' => $this->helper->buildPlanFactTable($labels, $plan, $fact, 'Заказчик', 'тыс. ед.'),
    ];
  }

}
