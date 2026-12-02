<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Service;

use Drupal\Core\Database\Connection;
use Drupal\puls_storage\Repository\CompanyRepository;
use Drupal\puls_widgets\Widget\DataSourceFormatter;

/**
 * Сервис агрегации и расчёта данных для раздела «Задолженность» (/d/debt).
 */
final class DebtDataService {

  private const D_DEBITOR_ALL = 'Дебиторская задолженность (Вся)';
  private const D_DEBITOR_BUYERS = 'Дебиторская задолженность покупателей';
  private const D_DEBITOR_LEGAL = 'В работе у юристов';

  private const D_CREDITOR_ALL = 'Кредиторская задолженность (Вся)';
  private const D_CREDITOR_SUPPLIERS = 'Кредиторская задолженность перед поставщиками';
  private const D_CREDITOR_ADVANCES = 'Кредиторская задолженность по авансам полученным';

  private const D_CREDIT_EXT = 'Кредиты внешние';
  private const D_LOAN_EXT = 'Займы внешние';
  private const D_LOAN_INT = 'Займы внутренние';

  public function __construct(
    private readonly Connection $database,
    private readonly CompanyRepository $companyRepository,
  ) {}

  /**
   * Возвращает список ID юридических лиц для расчёта задолженности.
   *
   * Для ГК (gk) суммируются все активные самостоятельные юрлица (исключая gk и jp);
   * для подразделений типа JP (jp -> st) применяется головное юрлицо.
   *
   * @return array{
   *   ids: int[],
   *   is_group: bool,
   *   effective_company: object|null,
   *   delegated_from_parent: bool,
   * }
   */
  public function resolveLegalScope(?object $company): array {
    if ($company === NULL) {
      return [
        'ids' => [],
        'is_group' => FALSE,
        'effective_company' => NULL,
        'delegated_from_parent' => FALSE,
      ];
    }

    if ((string) $company->code === 'gk') {
      $ids = [];
      foreach ($this->companyRepository->getHoldingLegalEntities() as $item) {
        $ids[] = (int) $item->id;
      }
      return [
        'ids' => $ids,
        'is_group' => TRUE,
        'effective_company' => $company,
        'delegated_from_parent' => FALSE,
      ];
    }

    $effective_id = $this->companyRepository->getEffectiveLegalEntityId((int) $company->id);
    $effective = $this->companyRepository->getById($effective_id);

    return [
      'ids' => [$effective_id],
      'is_group' => FALSE,
      'effective_company' => $effective,
      'delegated_from_parent' => $effective_id !== (int) $company->id,
    ];
  }

  /**
   * Вычисляет 4 контрольные даты остатков и окно тренда с начала предыдущего года.
   */
  public function buildSnapshotDates(int $year, int $month): array {
    $d_prev_year_start_dt = new \DateTimeImmutable(sprintf('%04d-01-01', $year - 1));
    $d_prev_dt = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
    $d_end_dt = $d_prev_dt->modify('+1 month');
    $d_start_dt = new \DateTimeImmutable(sprintf('%04d-01-01', $year));
    $d_yoy_dt = $d_end_dt->modify('-1 year');

    $series_dates = [];
    $cursor = $d_prev_year_start_dt;
    while ($cursor <= $d_end_dt) {
      $series_dates[] = [
        'date' => $cursor->format('Y-m-d'),
        'label' => $cursor->format('d.m.y'),
      ];
      $cursor = $cursor->modify('+1 month');
    }

    return [
      'd_prev_year_start' => $d_prev_year_start_dt->format('Y-m-d'),
      'd_yoy' => $d_yoy_dt->format('Y-m-d'),
      'd_start' => $d_start_dt->format('Y-m-d'),
      'd_prev' => $d_prev_dt->format('Y-m-d'),
      'd_end' => $d_end_dt->format('Y-m-d'),
      'labels' => [
        'd_prev_year_start' => $d_prev_year_start_dt->format('d.m.Y'),
        'd_yoy' => $d_yoy_dt->format('d.m.Y'),
        'd_start' => $d_start_dt->format('d.m.Y'),
        'd_prev' => $d_prev_dt->format('d.m.Y'),
        'd_end' => $d_end_dt->format('d.m.Y'),
      ],
      'series_dates' => $series_dates,
    ];
  }

  /**
   * Собирает полный пакет аналитики раздела «Задолженность».
   *
   * @param array<int, string>|null $only_widgets
   *   Необязательный фильтр ID виджетов (для изоляции трассировки и экономии запросов).
   */
  public function getDebtDashboardData(?object $company, int $year, int $month, ?array $only_widgets = NULL): array {
    $scope = $this->resolveLegalScope($company);
    $dates = $this->buildSnapshotDates($year, $month);
    $company_ids = $scope['ids'];
    $need = static fn(string $wid): bool => $only_widgets === NULL || in_array($wid, $only_widgets, TRUE);
    $need_kpi = $need('debt.kpi');

    $debitors = ($need_kpi || $need('debt.debitors_dynamics'))
      ? $this->buildDebitorsBlock($company_ids, $dates)
      : NULL;
    $creditors = ($need_kpi || $need('debt.creditors_dynamics'))
      ? $this->buildCreditorsBlock($company_ids, $dates)
      : NULL;
    $credits_loans = ($need_kpi || $need('debt.credits_loans'))
      ? $this->buildCreditsLoansBlock($company_ids, $dates)
      : NULL;
    $credits_13pts = $need('debt.credits_13pts')
      ? $this->buildCredits13PtsBlock($company_ids, $year)
      : NULL;
    $registry = ($need_kpi || $need('debt.registry'))
      ? $this->getDebtRegistry($company_ids, $dates['d_end'])
      : NULL;

    $kpis = [];
    if ($need_kpi) {
      $dz_end = $debitors['summary']['d_end'] ?? 0.0;
      $dz_start = $debitors['summary']['d_start'] ?? 0.0;
      $kz_end = $creditors['summary']['d_end'] ?? 0.0;
      $kz_start = $creditors['summary']['d_start'] ?? 0.0;
      $cr_end = $credits_loans['ext_credit_end'] ?? 0.0;
      $cr_start = $credits_loans['ext_credit_start'] ?? 0.0;

      // Плановый лимит на текущую закрытую дату d_end.
      $cr_plan_end = $this->fetchCreditPlanOnDate($company_ids, $dates['d_end']);
      $legal_end = $debitors['legal_end'] ?? 0.0;

      $kpis = [
        'dz_total' => $dz_end,
        'dz_delta_start' => $dz_end - $dz_start,
        'dz_delta_prev' => $dz_end - ($debitors['summary']['d_prev'] ?? 0.0),
        'kz_total' => $kz_end,
        'kz_delta_start' => $kz_end - $kz_start,
        'kz_delta_prev' => $kz_end - ($creditors['summary']['d_prev'] ?? 0.0),
        'credit_ext_total' => $cr_end,
        'credit_ext_delta_start' => $cr_end - $cr_start,
        'credit_ext_plan' => $cr_plan_end,
        'overdue_total' => $registry['totals']['overdue_amount'] ?? 0.0,
        'overdue_docs' => $registry['totals']['overdue_docs'] ?? 0,
        'legal_amount' => max($legal_end, $registry['totals']['legal_amount'] ?? 0.0),
      ];
    }

    return [
      'scope' => $scope,
      'dates' => $dates,
      'kpis' => $kpis,
      'debitors' => $debitors,
      'creditors' => $creditors,
      'credits_loans' => $credits_loans,
      'credits_13pts' => $credits_13pts,
      'registry' => $registry,
    ];
  }

  /**
   * Возвращает блок «Дебиторская задолженность»: 4-датная матрица + тренд с начала пред. года.
   */
  public function buildDebitorsBlock(array $company_ids, array $dates): array {
    $four_dates = [$dates['d_prev_year_start'], $dates['d_yoy'], $dates['d_start'], $dates['d_end']];
    $all_dates = array_unique(array_merge(
      $four_dates,
      [$dates['d_prev']],
      array_column($dates['series_dates'], 'date'),
    ));

    $raw = $this->fetchMetricMatrix($company_ids, 'debt.debitor', 'fact', $all_dates);
    $dim1 = $raw['dim1'];
    $dim2 = $raw['dim2'];

    $d_end = $dates['d_end'];
    $d_prev = $dates['d_prev'];
    $d_start = $dates['d_start'];
    $d_yoy = $dates['d_yoy'];

    $rows = [];
    $rows[] = $this->makeMatrixRow('Внешняя ДЗ — Всего', $dim1[self::D_DEBITOR_ALL] ?? [], $dates, TRUE, 0);
    $rows[] = $this->makeMatrixRow('В т.ч. покупатели', $dim1[self::D_DEBITOR_BUYERS] ?? [], $dates, FALSE, 1);
    $rows[] = $this->makeMatrixRow('В т.ч. в работе у юристов', $dim1[self::D_DEBITOR_LEGAL] ?? [], $dates, FALSE, 1);

    // Задолженность по холдингу (dim_id = 2) с объединением по нормализованному имени.
    $kccc_totals = $this->sumDimensionsByDate($dim2, $all_dates);
    $rows[] = $this->makeMatrixRow('ДЗ по холдингу — Всего', $kccc_totals, $dates, TRUE, 0);

    uasort($dim2, static fn(array $a, array $b): int => ($b['values'][$d_end] ?? 0.0) <=> ($a['values'][$d_end] ?? 0.0));
    foreach ($dim2 as $entry) {
      if (!$this->hasAnyNonZero($entry['values'], $four_dates)) {
        continue;
      }
      $rows[] = $this->makeMatrixRow($entry['label'], $entry['values'], $dates, FALSE, 1);
    }

    // Временной ряд для графика.
    $series_labels = [];
    $series_all = [];
    $series_buyers = [];
    $series_kccc = [];
    foreach ($dates['series_dates'] as $pt) {
      $dt = $pt['date'];
      $series_labels[] = $pt['label'];
      $series_all[] = $this->toMillions($dim1[self::D_DEBITOR_ALL][$dt] ?? NULL);
      $series_buyers[] = $this->toMillions($dim1[self::D_DEBITOR_BUYERS][$dt] ?? NULL);
      $series_kccc[] = $this->toMillions($kccc_totals[$dt] ?? NULL);
    }

    $raw_sources = $raw['sources'];
    $legal_sources = $raw['subkey_sources'][self::D_DEBITOR_LEGAL] ?? [];
    if (in_array('erp', $raw_sources, TRUE) || in_array('erp', $legal_sources, TRUE)) {
      $main_sources = array_values(array_diff($raw_sources, ['erp'])) ?: ['buh'];
      $data_source = DataSourceFormatter::combined([
        ['role' => 'Основная ДЗ', 'codes' => $main_sources],
        ['role' => 'В работе у юристов', 'codes' => $legal_sources ?: ['erp']],
      ]);
    }
    else {
      $data_source = DataSourceFormatter::fromCodes($raw_sources ?: ['buh']);
    }

    return [
      'rows' => $rows,
      'data_source' => $data_source,
      'summary' => [
        'd_end' => (float) ($dim1[self::D_DEBITOR_ALL][$d_end] ?? 0.0),
        'd_prev' => (float) ($dim1[self::D_DEBITOR_ALL][$d_prev] ?? 0.0),
        'd_start' => (float) ($dim1[self::D_DEBITOR_ALL][$d_start] ?? 0.0),
        'd_yoy' => (float) ($dim1[self::D_DEBITOR_ALL][$d_yoy] ?? 0.0),
      ],
      'legal_end' => (float) ($dim1[self::D_DEBITOR_LEGAL][$d_end] ?? 0.0),
      'chart' => [
        'labels' => $series_labels,
        'series' => [
          [
            'name' => 'ДЗ внешняя (вся)',
            'type' => 'line',
            'data' => $series_all,
            'color' => 'var(--chart-series-1)',
            'area' => TRUE,
            'width' => 3,
          ],
          [
            'name' => 'ДЗ покупателей',
            'type' => 'line',
            'data' => $series_buyers,
            'color' => 'var(--chart-series-2)',
            'dashed' => TRUE,
            'width' => 2,
          ],
          [
            'name' => 'ДЗ по холдингу',
            'type' => 'line',
            'data' => $series_kccc,
            'color' => 'var(--chart-series-7)',
            'width' => 2,
          ],
        ],
      ],
    ];
  }

  /**
   * Возвращает блок «Кредиторская задолженность»: 4-датная матрица + тренд с начала пред. года.
   */
  public function buildCreditorsBlock(array $company_ids, array $dates): array {
    $four_dates = [$dates['d_prev_year_start'], $dates['d_yoy'], $dates['d_start'], $dates['d_end']];
    $all_dates = array_unique(array_merge(
      $four_dates,
      [$dates['d_prev']],
      array_column($dates['series_dates'], 'date'),
    ));

    $raw = $this->fetchMetricMatrix($company_ids, 'debt.creditor', 'fact', $all_dates);
    $dim1 = $raw['dim1'];
    $dim2 = $raw['dim2'];

    $d_end = $dates['d_end'];
    $d_prev = $dates['d_prev'];
    $d_start = $dates['d_start'];
    $d_yoy = $dates['d_yoy'];

    $rows = [];
    $rows[] = $this->makeMatrixRow('Внешняя КЗ — Всего', $dim1[self::D_CREDITOR_ALL] ?? [], $dates, TRUE, 0);
    $rows[] = $this->makeMatrixRow('В т.ч. поставщикам', $dim1[self::D_CREDITOR_SUPPLIERS] ?? [], $dates, FALSE, 1);
    $rows[] = $this->makeMatrixRow('В т.ч. авансы полученные', $dim1[self::D_CREDITOR_ADVANCES] ?? [], $dates, FALSE, 1);

    $kccc_totals = $this->sumDimensionsByDate($dim2, $all_dates);
    $rows[] = $this->makeMatrixRow('КЗ по холдингу — Всего', $kccc_totals, $dates, TRUE, 0);

    uasort($dim2, static fn(array $a, array $b): int => ($b['values'][$d_end] ?? 0.0) <=> ($a['values'][$d_end] ?? 0.0));
    foreach ($dim2 as $entry) {
      if (!$this->hasAnyNonZero($entry['values'], $four_dates)) {
        continue;
      }
      $rows[] = $this->makeMatrixRow($entry['label'], $entry['values'], $dates, FALSE, 1);
    }

    $series_labels = [];
    $series_all = [];
    $series_suppliers = [];
    $series_advances = [];
    $series_kccc = [];
    foreach ($dates['series_dates'] as $pt) {
      $dt = $pt['date'];
      $series_labels[] = $pt['label'];
      $series_all[] = $this->toMillions($dim1[self::D_CREDITOR_ALL][$dt] ?? NULL);
      $series_suppliers[] = $this->toMillions($dim1[self::D_CREDITOR_SUPPLIERS][$dt] ?? NULL);
      $series_advances[] = $this->toMillions($dim1[self::D_CREDITOR_ADVANCES][$dt] ?? NULL);
      $series_kccc[] = $this->toMillions($kccc_totals[$dt] ?? NULL);
    }

    return [
      'rows' => $rows,
      'data_source' => DataSourceFormatter::fromCodes($raw['sources'] ?: ['buh']),
      'summary' => [
        'd_end' => (float) ($dim1[self::D_CREDITOR_ALL][$d_end] ?? 0.0),
        'd_prev' => (float) ($dim1[self::D_CREDITOR_ALL][$d_prev] ?? 0.0),
        'd_start' => (float) ($dim1[self::D_CREDITOR_ALL][$d_start] ?? 0.0),
        'd_yoy' => (float) ($dim1[self::D_CREDITOR_ALL][$d_yoy] ?? 0.0),
      ],
      'chart' => [
        'labels' => $series_labels,
        'series' => [
          [
            'name' => 'КЗ внешняя (вся)',
            'type' => 'line',
            'data' => $series_all,
            'color' => 'var(--chart-series-4)',
            'area' => TRUE,
            'width' => 3,
          ],
          [
            'name' => 'Перед поставщиками',
            'type' => 'line',
            'data' => $series_suppliers,
            'color' => 'var(--chart-series-2)',
            'dashed' => TRUE,
            'width' => 2,
          ],
          [
            'name' => 'Авансы полученные',
            'type' => 'line',
            'data' => $series_advances,
            'color' => 'var(--chart-series-5)',
            'width' => 2,
          ],
          [
            'name' => 'КЗ по холдингу',
            'type' => 'line',
            'data' => $series_kccc,
            'color' => 'var(--chart-series-7)',
            'width' => 2,
          ],
        ],
      ],
    ];
  }

  /**
   * Возвращает блок «Кредиты и займы» с колонкой «Неопл. % по займам».
   */
  public function buildCreditsLoansBlock(array $company_ids, array $dates): array {
    $four_dates = [$dates['d_prev_year_start'], $dates['d_yoy'], $dates['d_start'], $dates['d_end']];
    $all_dates = array_unique(array_merge($four_dates, array_column($dates['series_dates'], 'date')));

    $credit_raw = $this->fetchMetricMatrix($company_ids, 'debt.credit', 'fact', $all_dates);
    $loan_raw = $this->fetchMetricMatrix($company_ids, 'debt.loan', 'fact', $all_dates, TRUE);

    $d_end = $dates['d_end'];
    $d_prev = $dates['d_prev'];
    $d_start = $dates['d_start'];
    $d_yoy = $dates['d_yoy'];

    $ext_credit_vals = $credit_raw['dim1'][self::D_CREDIT_EXT] ?? [];
    $ext_loan_vals = $credit_raw['dim1'][self::D_LOAN_EXT] ?? [];
    $int_loan_vals = $credit_raw['dim1'][self::D_LOAN_INT] ?? [];
    $loan_by_counterparty = $loan_raw['dim2'];

    $rows = [];
    if ($this->hasAnyNonZero($ext_credit_vals, $four_dates)) {
      $rows[] = $this->makeMatrixRow('Кредиты внешние', $ext_credit_vals, $dates, TRUE, 0, NULL);
    }
    if ($this->hasAnyNonZero($ext_loan_vals, $four_dates)) {
      $rows[] = $this->makeMatrixRow('Займы внешние', $ext_loan_vals, $dates, TRUE, 0, NULL);
    }

    // Внутренние займы по холдингу: по каждой компании выводится строка и неоплаченные % на дату d_end.
    if ($loan_by_counterparty !== []) {
      $loan_totals = $this->sumDimensionsByDate($loan_by_counterparty, $four_dates);
      $extra_total = 0.0;
      foreach ($loan_by_counterparty as $entry) {
        $extra_total += (float) ($entry['extra'][$d_end] ?? 0.0);
      }
      if ($this->hasAnyNonZero($loan_totals, $four_dates)) {
        $rows[] = $this->makeMatrixRow('Внутренние займы по холдингу с % — Всего', $loan_totals, $dates, TRUE, 0, $extra_total);
      }

      uasort($loan_by_counterparty, static fn(array $a, array $b): int => ($b['values'][$d_end] ?? 0.0) <=> ($a['values'][$d_end] ?? 0.0));
      foreach ($loan_by_counterparty as $entry) {
        if (!$this->hasAnyNonZero($entry['values'], $four_dates)) {
          continue;
        }
        $rows[] = $this->makeMatrixRow(
          $entry['label'],
          $entry['values'],
          $dates,
          FALSE,
          1,
          (float) ($entry['extra'][$d_end] ?? 0.0),
        );
      }
    }
    elseif ($this->hasAnyNonZero($int_loan_vals, $four_dates)) {
      $rows[] = $this->makeMatrixRow('Займы по холдингу', $int_loan_vals, $dates, TRUE, 0, NULL);
    }

    $series_labels = [];
    $series_ext_cr = [];
    $series_int_loans = [];
    $loan_totals_series = $this->sumDimensionsByDate($loan_by_counterparty, array_column($dates['series_dates'], 'date'));
    foreach ($dates['series_dates'] as $pt) {
      $dt = $pt['date'];
      $series_labels[] = $pt['label'];
      $series_ext_cr[] = $this->toMillions($ext_credit_vals[$dt] ?? NULL);
      $loan_val = $loan_totals_series[$dt] ?? ($int_loan_vals[$dt] ?? NULL);
      $series_int_loans[] = $this->toMillions($loan_val);
    }

    $combined_sources = array_values(array_unique(array_merge($credit_raw['sources'], $loan_raw['sources'])));

    return [
      'rows' => $rows,
      'data_source' => DataSourceFormatter::fromCodes($combined_sources ?: ['buh']),
      'ext_credit_end' => (float) ($ext_credit_vals[$d_end] ?? 0.0),
      'ext_credit_start' => (float) ($ext_credit_vals[$d_start] ?? 0.0),
      'chart' => [
        'labels' => $series_labels,
        'series' => [
          [
            'name' => 'Кредиты внешние',
            'type' => 'bar',
            'data' => $series_ext_cr,
            'color' => 'var(--chart-series-1)',
          ],
          [
            'name' => 'Займы по холдингу',
            'type' => 'line',
            'data' => $series_int_loans,
            'color' => 'var(--chart-series-7)',
            'width' => 2.5,
          ],
        ],
      ],
    ];
  }

  /**
   * 13-точечный План-факт по банковским кредитам (01.01.Y .. 01.12.Y + 31.12.Y).
   *
   * Точка 31.12.Y для Факта нормализуется с датой 01.01.(Y+1), т.к. остаток
   * конца декабря выгружается из 1С на 1-е января следующего года.
   */
  public function buildCredits13PtsBlock(array $company_ids, int $year): array {
    $points_meta = [];
    for ($m = 1; $m <= 12; $m++) {
      $date = sprintf('%04d-%02d-01', $year, $m);
      $points_meta[] = [
        'date' => $date,
        'label' => sprintf('01.%02d.%d', $m, $year),
        'fact_dates' => [$date],
      ];
    }
    $dec31 = sprintf('%04d-12-31', $year);
    $next_jan1 = sprintf('%04d-01-01', $year + 1);
    $points_meta[] = [
      'date' => $dec31,
      'label' => '31.12.' . $year,
      'fact_dates' => [$dec31, $next_jan1],
    ];

    $all_plan_dates = array_column($points_meta, 'date');
    $all_fact_dates = array_unique(array_merge($all_plan_dates, [$next_jan1]));

    $plan_map = [];
    $fact_map = [];
    $plan_sources = [];
    $fact_sources = [];

    if ($company_ids !== []) {
      // План банковских кредитов: dimension_id = 1, sub_key = '' или 'Кредиты внешние'.
      $plan_query = $this->database->select('puls_kpi_metric', 'm')
        ->fields('m', ['period_date', 'source_system', 'value_money'])
        ->condition('metric_code', 'debt.credit')
        ->condition('record_type', 'plan')
        ->condition('dimension_id', 1)
        ->condition('company_id', $company_ids, 'IN')
        ->condition('period_date', $all_plan_dates, 'IN')
        ->condition('sub_key', ['', self::D_CREDIT_EXT], 'IN');
      foreach ($plan_query->execute() as $row) {
        $d = (string) $row->period_date;
        $val = (float) $row->value_money;
        $plan_map[$d] = ($plan_map[$d] ?? 0.0) + $val;
        if (abs($val) > 0.01) {
          $plan_sources[(string) $row->source_system] = TRUE;
        }
      }

      // Факт: внешние банковские кредиты (dimension_id = 1, sub_key = 'Кредиты внешние').
      $fact_query = $this->database->select('puls_kpi_metric', 'm');
      $fact_query->addField('m', 'period_date');
      $fact_query->addField('m', 'source_system');
      $fact_query->addExpression('SUM(m.value_money)', 'total');
      $fact_query->condition('metric_code', 'debt.credit')
        ->condition('record_type', 'fact')
        ->condition('dimension_id', 1)
        ->condition('sub_key', self::D_CREDIT_EXT)
        ->condition('company_id', $company_ids, 'IN')
        ->condition('period_date', $all_fact_dates, 'IN')
        ->groupBy('m.period_date')
        ->groupBy('m.source_system');
      foreach ($fact_query->execute() as $row) {
        $d = (string) $row->period_date;
        $val = (float) $row->total;
        $fact_map[$d] = ($fact_map[$d] ?? 0.0) + $val;
        if (abs($val) > 0.01) {
          $fact_sources[(string) $row->source_system] = TRUE;
        }
      }
    }

    $labels = [];
    $plan_mln = [];
    $fact_mln = [];
    $rows = [];

    foreach ($points_meta as $pt) {
      $d = $pt['date'];
      $plan_val = $plan_map[$d] ?? NULL;
      $fact_val = NULL;
      foreach ($pt['fact_dates'] as $fd) {
        if (array_key_exists($fd, $fact_map)) {
          $fact_val = $fact_map[$fd];
          break;
        }
      }

      $labels[] = $pt['label'];
      $plan_mln[] = $plan_val !== NULL ? $this->toMillions($plan_val) : NULL;
      $fact_mln[] = $fact_val !== NULL ? $this->toMillions($fact_val) : NULL;

      $diff = ($fact_val !== NULL && $plan_val !== NULL) ? ($fact_val - $plan_val) : NULL;
      $pct = ($fact_val !== NULL && $plan_val !== NULL && abs($plan_val) > 0.01)
        ? round(($fact_val / $plan_val) * 100, 1)
        : NULL;

      $rows[] = [
        'date' => $d,
        'label' => $pt['label'],
        'plan' => $plan_val,
        'fact' => $fact_val,
        'diff' => $diff,
        'pct' => $pct,
      ];
    }

    return [
      'year' => $year,
      'rows' => $rows,
      'data_source' => DataSourceFormatter::planFact(
        array_keys($plan_sources) ?: ['manual'],
        array_keys($fact_sources) ?: ['buh'],
      ),
      'chart' => [
        'labels' => $labels,
        'series' => [
          [
            'name' => 'Факт (внешние кредиты)',
            'type' => 'line',
            'data' => $fact_mln,
            'color' => 'var(--chart-series-1)',
            'area' => TRUE,
            'width' => 3,
          ],
          [
            'name' => 'План (лимит)',
            'type' => 'line',
            'data' => $plan_mln,
            'color' => 'var(--chart-series-4)',
            'dashed' => TRUE,
            'width' => 2,
          ],
        ],
      ],
    ];
  }

  /**
   * Строит 3-уровневую иерархию реестра реализаций (Контрагент -> Договор -> Документ).
   */
  public function getDebtRegistry(array $company_ids, string $reference_date): array {
    if ($company_ids === []) {
      return [
        'clients' => [],
        'totals' => [
          'clients_count' => 0,
          'docs_count' => 0,
          'doc_amount' => 0.0,
          'debt_amount' => 0.0,
          'overdue_amount' => 0.0,
          'overdue_docs' => 0,
          'legal_amount' => 0.0,
          'legal_docs' => 0,
        ],
      ];
    }

    $query = $this->database->select('puls_debt_realization', 'r');
    $query->leftJoin('puls_client', 'c', 'c.id = r.client_id');
    $query->leftJoin('puls_company', 'comp', 'comp.id = r.company_id');
    $query->fields('r', [
      'id', 'company_id', 'client_id', 'contract_num', 'contract_date',
      'order_num', 'order_date', 'doc_num', 'doc_date', 'due_date',
      'doc_amount', 'debt_amount', 'in_legal',
    ]);
    $query->addField('c', 'name', 'client_name');
    $query->addField('c', 'inn', 'client_inn');
    $query->addField('c', 'client_group', 'client_group');
    $query->addField('comp', 'short_name', 'company_short');
    $query->condition('r.company_id', $company_ids, 'IN');
    $query->orderBy('c.name', 'ASC');
    $query->orderBy('r.contract_num', 'ASC');
    $query->orderBy('r.doc_date', 'ASC');

    $ref_dt = new \DateTimeImmutable($reference_date);
    $clients = [];

    $totals = [
      'clients_count' => 0,
      'docs_count' => 0,
      'doc_amount' => 0.0,
      'debt_amount' => 0.0,
      'overdue_amount' => 0.0,
      'overdue_docs' => 0,
      'legal_amount' => 0.0,
      'legal_docs' => 0,
    ];

    foreach ($query->execute() as $row) {
      $cid = (int) $row->client_id;
      $client_name = trim((string) ($row->client_name ?? 'Контрагент #' . $cid));
      $contract_num = trim((string) ($row->contract_num ?? ''));
      $contract_date = (string) ($row->contract_date ?? '');
      $contract_title = $contract_num !== ''
        ? 'Договор № ' . $contract_num . ($contract_date !== '' ? ' от ' . $this->formatDate($contract_date) : '')
        : 'Без указания договора';
      $contract_key = $cid . '::' . md5($contract_title);

      $doc_amount = (float) $row->doc_amount;
      $debt_amount = (float) $row->debt_amount;
      $in_legal = (bool) $row->in_legal;

      $overdue_days = 0;
      $due_date = (string) ($row->due_date ?? '');
      if ($due_date !== '' && $debt_amount > 0.01) {
        $due_dt = new \DateTimeImmutable($due_date);
        if ($due_dt < $ref_dt) {
          $overdue_days = (int) $due_dt->diff($ref_dt)->days;
        }
      }
      $is_overdue = $overdue_days > 0;

      if (!isset($clients[$cid])) {
        $clients[$cid] = [
          'row_id' => 'c-' . $cid,
          'client_id' => $cid,
          'name' => $client_name,
          'inn' => trim((string) ($row->client_inn ?? '')),
          'client_group' => trim((string) ($row->client_group ?? '')),
          'doc_amount' => 0.0,
          'debt_amount' => 0.0,
          'overdue_amount' => 0.0,
          'max_overdue_days' => 0,
          'has_legal' => FALSE,
          'has_overdue' => FALSE,
          'docs_count' => 0,
          'contracts' => [],
        ];
      }

      if (!isset($clients[$cid]['contracts'][$contract_key])) {
        $clients[$cid]['contracts'][$contract_key] = [
          'row_id' => 'k-' . $cid . '-' . substr(md5($contract_key), 0, 8),
          'parent_id' => 'c-' . $cid,
          'title' => $contract_title,
          'doc_amount' => 0.0,
          'debt_amount' => 0.0,
          'overdue_amount' => 0.0,
          'max_overdue_days' => 0,
          'has_legal' => FALSE,
          'has_overdue' => FALSE,
          'docs' => [],
        ];
      }

      $doc_entry = [
        'row_id' => 'd-' . (int) $row->id,
        'parent_id' => $clients[$cid]['contracts'][$contract_key]['row_id'],
        'company_short' => (string) ($row->company_short ?? ''),
        'doc_num' => trim((string) ($row->doc_num ?? '')),
        'doc_date' => $this->formatDate((string) ($row->doc_date ?? '')),
        'doc_date_raw' => (string) ($row->doc_date ?? ''),
        'order_num' => trim((string) ($row->order_num ?? '')),
        'due_date' => $this->formatDate($due_date),
        'due_date_raw' => $due_date,
        'doc_amount' => $doc_amount,
        'debt_amount' => $debt_amount,
        'overdue_days' => $overdue_days,
        'is_overdue' => $is_overdue,
        'in_legal' => $in_legal,
      ];

      $clients[$cid]['contracts'][$contract_key]['docs'][] = $doc_entry;
      $clients[$cid]['contracts'][$contract_key]['doc_amount'] += $doc_amount;
      $clients[$cid]['contracts'][$contract_key]['debt_amount'] += $debt_amount;
      if ($is_overdue) {
        $clients[$cid]['contracts'][$contract_key]['overdue_amount'] += $debt_amount;
        $clients[$cid]['contracts'][$contract_key]['has_overdue'] = TRUE;
        if ($overdue_days > $clients[$cid]['contracts'][$contract_key]['max_overdue_days']) {
          $clients[$cid]['contracts'][$contract_key]['max_overdue_days'] = $overdue_days;
        }
      }
      if ($in_legal) {
        $clients[$cid]['contracts'][$contract_key]['has_legal'] = TRUE;
      }

      $clients[$cid]['doc_amount'] += $doc_amount;
      $clients[$cid]['debt_amount'] += $debt_amount;
      $clients[$cid]['docs_count']++;
      if ($is_overdue) {
        $clients[$cid]['overdue_amount'] += $debt_amount;
        $clients[$cid]['has_overdue'] = TRUE;
        if ($overdue_days > $clients[$cid]['max_overdue_days']) {
          $clients[$cid]['max_overdue_days'] = $overdue_days;
        }
      }
      if ($in_legal) {
        $clients[$cid]['has_legal'] = TRUE;
      }

      $totals['docs_count']++;
      $totals['doc_amount'] += $doc_amount;
      $totals['debt_amount'] += $debt_amount;
      if ($is_overdue) {
        $totals['overdue_docs']++;
        $totals['overdue_amount'] += $debt_amount;
      }
      if ($in_legal) {
        $totals['legal_docs']++;
        $totals['legal_amount'] += $debt_amount;
      }
    }

    // Сортируем контрагентов по сумме остатка долга по убыванию.
    uasort($clients, static fn(array $a, array $b): int => $b['debt_amount'] <=> $a['debt_amount']);
    $totals['clients_count'] = count($clients);

    return [
      'clients' => array_values($clients),
      'totals' => $totals,
    ];
  }

  /**
   * Загружает значения метрики по датам, разделяя dimension_id=1 и dimension_id=2.
   */
  private function fetchMetricMatrix(
    array $company_ids,
    string $metric_code,
    string $record_type,
    array $dates,
    bool $include_extra = FALSE,
  ): array {
    $dim1 = [];
    $dim2 = [];
    $sources = [];
    $subkey_sources = [];

    if ($company_ids === [] || $dates === []) {
      return [
        'dim1' => $dim1,
        'dim2' => $dim2,
        'sources' => [],
        'subkey_sources' => [],
      ];
    }

    $query = $this->database->select('puls_kpi_metric', 'm')
      ->fields('m', ['dimension_id', 'sub_key', 'period_date', 'source_system', 'value_money', 'value_money_extra'])
      ->condition('metric_code', $metric_code)
      ->condition('record_type', $record_type)
      ->condition('company_id', $company_ids, 'IN')
      ->condition('period_date', array_values($dates), 'IN');

    foreach ($query->execute() as $row) {
      $dim_id = (int) $row->dimension_id;
      $sub_key = trim((string) $row->sub_key);
      $date = (string) $row->period_date;
      $src = (string) $row->source_system;
      $val = (float) $row->value_money;
      $extra = (float) ($row->value_money_extra ?? 0.0);

      if (abs($val) > 0.01 || abs($extra) > 0.01) {
        $sources[$src] = TRUE;
        if ($dim_id === 1 && $sub_key !== '') {
          $subkey_sources[$sub_key][$src] = TRUE;
        }
      }

      if ($dim_id === 1) {
        $dim1[$sub_key][$date] = ($dim1[$sub_key][$date] ?? 0.0) + $val;
      }
      elseif ($dim_id === 2) {
        $norm_key = mb_strtoupper($sub_key);
        if (!isset($dim2[$norm_key])) {
          $dim2[$norm_key] = [
            'label' => $sub_key,
            'values' => [],
            'extra' => [],
          ];
        }
        $dim2[$norm_key]['values'][$date] = ($dim2[$norm_key]['values'][$date] ?? 0.0) + $val;
        if ($include_extra) {
          $dim2[$norm_key]['extra'][$date] = ($dim2[$norm_key]['extra'][$date] ?? 0.0) + $extra;
        }
      }
    }

    $subkey_list = [];
    foreach ($subkey_sources as $sk => $map) {
      $subkey_list[$sk] = array_keys($map);
    }

    return [
      'dim1' => $dim1,
      'dim2' => $dim2,
      'sources' => array_keys($sources),
      'subkey_sources' => $subkey_list,
    ];
  }

  /**
   * Загружает плановый лимит по внешним кредитам на указанную дату.
   */
  private function fetchCreditPlanOnDate(array $company_ids, string $date): float {
    if ($company_ids === []) {
      return 0.0;
    }
    $query = $this->database->select('puls_kpi_metric', 'm');
    $query->addExpression('SUM(m.value_money)', 'total');
    $query->condition('metric_code', 'debt.credit')
      ->condition('record_type', 'plan')
      ->condition('dimension_id', 1)
      ->condition('company_id', $company_ids, 'IN')
      ->condition('period_date', $date)
      ->condition('sub_key', ['', self::D_CREDIT_EXT], 'IN');
    return (float) ($query->execute()->fetchField() ?? 0.0);
  }

  /**
   * Суммирует все контрагентские записи внутригрупповой задолженности по датам.
   *
   * @return array<string, float>
   */
  private function sumDimensionsByDate(array $dim2, array $dates): array {
    $totals = [];
    foreach ($dates as $d) {
      $sum = 0.0;
      $found = FALSE;
      foreach ($dim2 as $entry) {
        if (array_key_exists($d, $entry['values'])) {
          $sum += $entry['values'][$d];
          $found = TRUE;
        }
      }
      if ($found) {
        $totals[$d] = $sum;
      }
    }
    return $totals;
  }

  /**
   * Формирует строку 4-датной матрицы сравнения с дельтами.
   */
  private function makeMatrixRow(
    string $label,
    array $values_by_date,
    array $dates,
    bool $is_group,
    int $indent,
    ?float $unpaid_interest = NULL,
  ): array {
    $d_prev_year_start = $values_by_date[$dates['d_prev_year_start']] ?? 0.0;
    $d_yoy = $values_by_date[$dates['d_yoy']] ?? 0.0;
    $d_start = $values_by_date[$dates['d_start']] ?? 0.0;
    $d_prev = $values_by_date[$dates['d_prev']] ?? 0.0;
    $d_end = $values_by_date[$dates['d_end']] ?? 0.0;

    return [
      'label' => $label,
      'is_group' => $is_group,
      'indent' => $indent,
      'd_prev_year_start' => $d_prev_year_start,
      'd_yoy' => $d_yoy,
      'd_start' => $d_start,
      'd_prev' => $d_prev,
      'd_end' => $d_end,
      'delta_start' => $d_end - $d_start,
      'delta_yoy' => $d_end - $d_yoy,
      'delta_prev' => $d_end - $d_prev,
      'unpaid_interest' => $unpaid_interest,
    ];
  }

  private function hasAnyNonZero(array $values_by_date, array $dates): bool {
    foreach ($dates as $d) {
      if (isset($values_by_date[$d]) && abs((float) $values_by_date[$d]) > 0.01) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function toMillions(?float $rub): ?float {
    return $rub === NULL ? NULL : round($rub / 1_000_000, 1);
  }

  private function formatDate(string $ymd): string {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) {
      return $ymd;
    }
    return $m[3] . '.' . $m[2] . '.' . $m[1];
  }

}
