<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Service;

use Drupal\Core\Database\Connection;
use Drupal\puls_widgets\Widget\DataSourceFormatter;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис данных раздела «Деньги и бюджеты» (/d/finance)">
// Назначение: формирует данные для всех виджетов раздела finance:
//   - finance.gk_cash_income, finance.gk_result (сводка ДС и финреза по предприятиям ГК);
//   - finance.cash_income_yoy, finance.cash_income_plan_fact (поступления ДС по месяцам/сезонам);
//   - finance.bdds_month, finance.bdds_cumulative (матрица БДДС из puls_bdds_item + manual.bdds);
//   - finance.bdr_month, finance.bdr_cumulative (матрица БДР из puls_bdr_item + manual.bdr);
//   - finance.reg_expenses (ручной план/факт расходов на регистрацию СЗР для ТД).
// Примечание: в БД значения manual.bdr и manual.bdds хранятся в тыс. руб.: value_money — нарастающим итогом,
// value_money_extra — сумма за выбранный месяц.
//</editor-fold>

/**
 * Сервис денежных потоков и бюджетов (БДДС, БДР).
 */
final class FinanceDataService {

  public function __construct(
    private readonly Connection $database,
    private readonly ReportQueryHelper $helper,
  ) {}

  /**
   * Собирает данные по секции finance для компании и периода.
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

    $data = [
      'company' => $company,
      'period' => $period,
    ];

    if ($code === 'gk') {
      if ($need('finance.gk_cash_income')) {
        $data['gk_cash_income'] = $this->getGkSummaryMetric('manual.gk_cash_income', $year, $month);
      }
      if ($need('finance.gk_result')) {
        $data['gk_result'] = $this->getGkSummaryMetric('manual.gk_result', $year, $month);
      }
      return $data;
    }

    if ($need('finance.cash_income_yoy')) {
      $data['cash_income_yoy'] = $this->getCashIncomeYoY($company, $year);
    }
    if ($need('finance.cash_income_plan_fact')) {
      $data['cash_income_plan_fact'] = $this->getCashIncomePlanFact($company, $year);
    }

    if ($code !== 'jp') {
      if ($need('finance.bdds_month')) {
        $data['bdds_month'] = $this->getBudgetMatrix($company, $year, $month, 'bdds', 'month');
      }
      if ($need('finance.bdds_cumulative')) {
        $data['bdds_cumulative'] = $this->getBudgetMatrix($company, $year, $month, 'bdds', 'cumulative');
      }
      if ($need('finance.bdr_month')) {
        $data['bdr_month'] = $this->getBudgetMatrix($company, $year, $month, 'bdr', 'month');
      }
      if ($need('finance.bdr_cumulative')) {
        $data['bdr_cumulative'] = $this->getBudgetMatrix($company, $year, $month, 'bdr', 'cumulative');
      }
    }

    if ($code === 'td' && $need('finance.reg_expenses')) {
      $data['reg_expenses'] = $this->getRegExpenses($company, $year);
    }

    return $data;
  }

  /**
   * Поступление ДС или финрез по предприятиям Холдинга (manual.gk_cash_income / manual.gk_result).
   *
   * @return array<string, mixed>
   */
  public function getGkSummaryMetric(string $metric_code, int $year, int $month): array {
    $period_date = sprintf('%04d-%02d-01', $year, $month);
    $rows = $this->database->query(
      "SELECT COALESCE(NULLIF(m.dimension_id, 0), m.company_id) AS target_cid,
              c.code, c.short_name, m.record_type,
              SUM(m.value_money) AS total,
              MAX(CASE WHEN m.dimension_type = 'company' THEN 1 ELSE 0 END) AS is_override
       FROM {puls_kpi_metric} m
       INNER JOIN {puls_company} c ON c.id = COALESCE(NULLIF(m.dimension_id, 0), m.company_id)
       WHERE m.metric_code = :mc
         AND m.period_date = :pd
         AND m.record_type IN ('plan', 'fact')
         AND (m.dimension_type = '' OR m.dimension_type = 'company')
       GROUP BY target_cid, c.code, c.short_name, m.record_type, m.dimension_type, c.sort_order
       ORDER BY c.sort_order ASC, target_cid ASC, is_override ASC",
      [':mc' => $metric_code, ':pd' => $period_date],
    )->fetchAll();

    $by_comp = [];
    foreach ($rows as $r) {
      $cid = (int) $r->target_cid;
      if (!isset($by_comp[$cid])) {
        $by_comp[$cid] = [
          'short_name' => (string) $r->short_name,
          'plan' => 0.0,
          'fact' => 0.0,
        ];
      }
      $by_comp[$cid][(string) $r->record_type] = round(((float) $r->total) / 1000000.0, 2);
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
      'data_source' => DataSourceFormatter::single('manual', 'Ручной свод по предприятиям ГК'),
      'table' => $this->helper->buildPlanFactTable($labels, $plan, $fact, 'Предприятие', 'млн ₽'),
    ];
  }

  /**
   * Поступление ДС год к году.
   *
   * @return array<string, mixed>
   */
  public function getCashIncomeYoY(object $company, int $year): array {
    $months = $this->helper->getMonthLabels()['short'];
    $years = [$year - 2, $year - 1, $year];
    $yearly = [];
    $series = [];
    $fact_sources = [];

    foreach ($years as $yr) {
      $meta = $this->helper->getMonthlyCashIncomeSeriesWithMeta($company, $yr, ['fact']);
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

    $default_src = $company->code === 'jp' ? 'manual' : 'erp';

    return [
      'labels' => $months,
      'series' => $series,
      'has_data' => $series !== [],
      'data_source' => DataSourceFormatter::fromCodes($fact_sources ?: [$default_src], 'Факт поступления ДС'),
      'table' => $this->helper->buildSeasonMatrixTable($months, $yearly, 'млн ₽'),
    ];
  }

  /**
   * План-факт поступления ДС за год.
   *
   * @return array<string, mixed>
   */
  public function getCashIncomePlanFact(object $company, int $year): array {
    $months = $this->helper->getMonthLabels()['short'];
    $meta = $this->helper->getMonthlyCashIncomeSeriesWithMeta($company, $year);
    $scaled = $this->helper->toScaledPair($meta['series'], 1000000.0, 2);
    $default_src = $company->code === 'jp' ? 'manual' : 'erp';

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
   * Иерархическая матрица БДДС или БДР (за месяц / нарастающим итогом).
   *
   * @return array<string, mixed>
   */
  public function getBudgetMatrix(object $company, int $year, int $month, string $type, string $scope): array {
    $dict_table = $type === 'bdds' ? 'puls_bdds_item' : 'puls_bdr_item';
    $metric_code = $type === 'bdds' ? 'manual.bdds' : 'manual.bdr';
    $period_date = sprintf('%04d-%02d-01', $year, $month);
    $value_col = $scope === 'month' ? 'value_money_extra' : 'value_money';

    if ($type === 'bdr') {
      $sheet_payload = $this->database->select('puls_kpi_metric', 'm')
        ->fields('m', ['payload'])
        ->condition('metric_code', 'manual.bdr_sheet')
        ->condition('company_id', (int) $company->id)
        ->condition('period_date', $period_date)
        ->condition('record_type', $scope)
        ->condition('dimension_type', 'sheet')
        ->condition('dimension_id', 0)
        ->condition('sub_key', '')
        ->range(0, 1)
        ->execute()
        ->fetchField();

      if (is_string($sheet_payload) && $sheet_payload !== '') {
        $decoded = json_decode($sheet_payload, TRUE);
        if (is_array($decoded) && !empty($decoded['headers']) && !empty($decoded['rows'])) {
          return $this->buildCustomSheetMatrix($decoded);
        }
      }
    }

    $items = $this->database->query(
      "SELECT id, parent_id, code, name, sort_order
       FROM {{$dict_table}}
       WHERE is_active = 1
       ORDER BY sort_order ASC, id ASC",
    )->fetchAll();

    $values = [];
    $rows = $this->database->query(
      "SELECT dimension_id, record_type, {$value_col} AS val
       FROM {puls_kpi_metric}
       WHERE metric_code = :mc
         AND company_id = :cid
         AND period_date = :pd
         AND record_type IN ('plan', 'fact')",
      [':mc' => $metric_code, ':cid' => (int) $company->id, ':pd' => $period_date],
    )->fetchAll();

    foreach ($rows as $r) {
      $values[(int) $r->dimension_id][(string) $r->record_type] = (float) $r->val;
    }

    $by_parent = [];
    foreach ($items as $item) {
      $by_parent[(int) $item->parent_id][] = $item;
    }

    $flat_rows = [];
    $append_branch = function (int $parent_id, int $indent) use (&$append_branch, &$flat_rows, $by_parent, $values): void {
      foreach ($by_parent[$parent_id] ?? [] as $node) {
        $nid = (int) $node->id;
        $has_children = !empty($by_parent[$nid]);
        $p = (float) ($values[$nid]['plan'] ?? 0.0);
        $f = (float) ($values[$nid]['fact'] ?? 0.0);

        if (abs($p) < 0.0001 && abs($f) < 0.0001 && !$has_children) {
          continue;
        }
        // Если родительская группа пуста по детям и не имеет значений — пропускаем.
        if (abs($p) < 0.0001 && abs($f) < 0.0001 && $has_children) {
          $child_has_val = FALSE;
          foreach ($by_parent[$nid] as $ch) {
            $ch_p = (float) ($values[(int) $ch->id]['plan'] ?? 0.0);
            $ch_f = (float) ($values[(int) $ch->id]['fact'] ?? 0.0);
            if (abs($ch_p) > 0.0001 || abs($ch_f) > 0.0001) {
              $child_has_val = TRUE;
              break;
            }
          }
          if (!$child_has_val) {
            continue;
          }
        }

        $diff = $f - $p;
        $pct = $this->helper->calcPercent($f, $p);
        $flat_rows[] = [
          'id' => $nid,
          'name' => (string) $node->name,
          'indent' => $indent,
          'is_group' => $indent === 0 || $has_children,
          'plan' => $p,
          'fact' => $f,
          'diff' => $diff,
          'pct' => $pct,
          'cells' => [
            (string) $node->name,
            $this->helper->formatNumber($p, 0),
            $this->helper->formatNumber($f, 0),
            ($diff > 0 ? '+' : '') . $this->helper->formatNumber($diff, 0),
            $pct !== NULL ? $this->helper->formatNumber($pct, 1) . '%' : '—',
          ],
        ];
        if ($has_children) {
          $append_branch($nid, $indent + 1);
        }
      }
    };

    if ($values !== []) {
      $append_branch(0, 0);
    }

    return [
      'format' => 'standard',
      'is_wide' => FALSE,
      'has_data' => $flat_rows !== [],
      'data_source' => DataSourceFormatter::single('manual', 'Ручной ввод / загрузка из Excel'),
      'headers' => ['Статья бюджета', 'План, тыс. ₽', 'Факт, тыс. ₽', 'Откл., тыс. ₽', 'Вып., %'],
      'rows' => $flat_rows,
      'export_rows' => array_map(
        static fn(array $r): array => [
          'cells' => [str_repeat('  ', (int) $r['indent']) . $r['cells'][0], $r['cells'][1], $r['cells'][2], $r['cells'][3], $r['cells'][4]],
          'is_group' => (bool) $r['is_group'],
          'indent' => (int) $r['indent'],
        ],
        $flat_rows,
      ),
    ];
  }

  /**
   * Формирует матрицу отображения и экспорта для произвольной таблицы БДР из Excel.
   *
   * @return array<string, mixed>
   */
  private function buildCustomSheetMatrix(array $sheet): array {
    $corner = trim((string) ($sheet['corner'] ?? ''));
    $raw_headers = array_values(array_map(static fn(mixed $h): string => trim((string) $h), (array) ($sheet['headers'] ?? [])));
    $col_count = count($raw_headers);
    $all_headers = array_merge([$corner !== '' ? $corner : 'Показатель'], $raw_headers);

    $twig_rows = [];
    $export_rows = [];

    foreach ((array) ($sheet['rows'] ?? []) as $r) {
      if (!is_array($r)) {
        continue;
      }
      $style = (string) ($r['style'] ?? 'normal');
      $label = (string) ($r['label'] ?? '');
      $is_group = in_array($style, ['bold', 'total_span', 'section'], TRUE);

      if ($style === 'divider') {
        $twig_rows[] = [
          'style' => 'divider',
          'is_group' => FALSE,
          'indent' => 0,
          'cells' => [],
        ];
        $export_rows[] = [
          'style' => 'divider',
          'is_group' => FALSE,
          'indent' => 0,
          'cells' => [],
        ];
        continue;
      }

      if ($style === 'section') {
        $twig_rows[] = [
          'style' => 'section',
          'is_group' => TRUE,
          'indent' => 0,
          'cells' => [['text' => $label, 'is_num' => FALSE, 'is_neg' => FALSE]],
        ];
        $export_rows[] = [
          'style' => 'section',
          'is_group' => TRUE,
          'indent' => 0,
          'cells' => [$label],
        ];
        continue;
      }

      if ($style === 'total_span') {
        $parsed = $this->formatSheetCell((string) ($r['span_value'] ?? ''), 'bold');
        $twig_rows[] = [
          'style' => 'total_span',
          'is_group' => TRUE,
          'indent' => 0,
          'cells' => [['text' => $label, 'is_num' => FALSE, 'is_neg' => FALSE]],
          'span_text' => $parsed['text'],
          'span_neg' => $parsed['is_neg'],
          'colspan' => $col_count,
        ];
        $export_rows[] = [
          'style' => 'total_span',
          'is_group' => TRUE,
          'indent' => 0,
          'cells' => [$label],
          'span_value' => $parsed['export'],
          'colspan' => $col_count,
        ];
        continue;
      }

      $cells_twig = [['text' => $label, 'is_num' => FALSE, 'is_neg' => FALSE]];
      $cells_export = [$label];
      $raw_cells = is_array($r['cells'] ?? NULL) ? array_values($r['cells']) : [];

      for ($i = 0; $i < $col_count; $i++) {
        $parsed = $this->formatSheetCell((string) ($raw_cells[$i] ?? ''), $style);
        $cells_twig[] = [
          'text' => $parsed['text'],
          'is_num' => $parsed['is_num'],
          'is_neg' => $parsed['is_neg'],
        ];
        $cells_export[] = $parsed['export'];
      }

      $twig_rows[] = [
        'style' => $style,
        'is_group' => $is_group,
        'indent' => 0,
        'cells' => $cells_twig,
      ];
      $export_rows[] = [
        'style' => $style,
        'is_group' => $is_group,
        'indent' => 0,
        'cells' => $cells_export,
      ];
    }

    return [
      'format' => 'sheet',
      'is_wide' => $col_count >= 5,
      'has_data' => $twig_rows !== [],
      'data_source' => DataSourceFormatter::single('manual', 'Ручной ввод / загрузка из Excel'),
      'corner' => $corner,
      'headers' => $all_headers,
      'rows' => $twig_rows,
      'export_rows' => $export_rows,
    ];
  }

  /**
   * Форматирует строковую ячейку матрицы для HTML-таблицы и экспорта в XLSX.
   *
   * @return array{text: string, is_num: bool, is_neg: bool, export: mixed}
   */
  private function formatSheetCell(string $raw, string $style): array {
    $trimmed = trim($raw);
    if ($trimmed === '') {
      return [
        'text' => '',
        'is_num' => FALSE,
        'is_neg' => FALSE,
        'export' => '',
      ];
    }

    $has_pct = str_contains($trimmed, '%');
    $clean = preg_replace('/[\s\x{00A0}\x{202F}%]+/u', '', $trimmed) ?? '';
    $clean = str_replace(['−', '–', ','], ['-', '-', '.'], $clean);
    if (substr_count($clean, '.') > 1) {
      $parts = explode('.', $clean);
      $last = array_pop($parts);
      $clean = implode('', $parts) . '.' . $last;
    }

    if ($clean !== '' && is_numeric($clean)) {
      $num = (float) $clean;
      if ($style === 'percent' || $has_pct) {
        return [
          'text' => $this->helper->formatNumber($num, 2) . ($has_pct ? '%' : ''),
          'is_num' => TRUE,
          'is_neg' => $num < 0,
          'export' => ['value' => $num, 'format' => 'decimal2'],
        ];
      }

      $decimals = abs($num - round($num)) < 0.005 ? 0 : 2;
      return [
        'text' => $this->helper->formatNumber($num, $decimals),
        'is_num' => TRUE,
        'is_neg' => $num < 0,
        'export' => [
          'value' => $decimals === 0 ? (int) round($num) : $num,
          'format' => $decimals === 0 ? 'int' : 'decimal2',
        ],
      ];
    }

    return [
      'text' => $trimmed,
      'is_num' => FALSE,
      'is_neg' => FALSE,
      'export' => $trimmed,
    ];
  }

  /**
   * План-факт расходов на регистрацию СЗР (ручной ввод ТД).
   *
   * @return array<string, mixed>
   */
  public function getRegExpenses(object $company, int $year): array {
    $months = $this->helper->getMonthLabels()['short'];
    $raw = $this->helper->getKpiMonthlySeries('finance.reg_expenses', (int) $company->id, $year);
    $scaled = $this->helper->toScaledPair($raw, 1000000.0, 2);

    return [
      'labels' => $months,
      'plan' => $scaled['plan'],
      'fact' => $scaled['fact'],
      'has_data' => $this->helper->hasNonZeroValues($scaled['plan'], $scaled['fact']),
      'data_source' => DataSourceFormatter::single('manual', 'Ручной ввод / загрузка из Excel'),
      'table' => $this->helper->buildPlanFactTable($months, $scaled['plan'], $scaled['fact'], 'Месяц', 'млн ₽'),
    ];
  }

}
