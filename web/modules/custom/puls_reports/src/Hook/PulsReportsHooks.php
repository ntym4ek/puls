<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\puls_reports\Service\InvestmentsDataService;

//<editor-fold defaultstate="collapsed" desc="Описание: хуки модуля puls_reports (темизация таблиц и схемы Excel-ввода)">
// Назначение: регистрирует Twig-шаблоны модуля (puls_overview_favorites, puls_report_matrix_table,
// puls_report_empty_hint) и наполняет hook_puls_manual_schemas_alter() для всех редактируемых виджетов
// разделов sales, finance, production, investments и hr (включая бывшие JPG-слайды).
//</editor-fold>

/**
 * Хуки модуля puls_reports.
 */
final class PulsReportsHooks {

  /**
   * Реализует hook_theme().
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'puls_overview_favorites' => [
        'variables' => [
          'cards' => [],
        ],
      ],
      'puls_report_matrix_table' => [
        'variables' => [
          'headers' => [],
          'rows' => [],
          'empty_text' => '',
          'sticky_first_col' => FALSE,
        ],
      ],
      'puls_report_empty_hint' => [
        'variables' => [
          'title' => '',
          'description' => '',
        ],
      ],
    ];
  }

  /**
   * Реализует hook_puls_manual_schemas_alter() для модального Excel-редактора.
   */
  #[Hook('puls_manual_schemas_alter')]
  public function pulsManualSchemasAlter(array &$schemas, array $context): void {
    $widget_id = (string) ($context['widget_id'] ?? '');
    $company_id = (int) ($context['company_id'] ?? 0);
    $year = (int) ($context['year'] ?? date('Y'));
    $month = (int) ($context['month'] ?? date('n'));

    if ($widget_id === '' || $company_id <= 0) {
      return;
    }

    /** @var \Drupal\puls_storage\Repository\CompanyRepository $company_repo */
    $company_repo = \Drupal::service('puls_storage.company_repository');
    $company = $company_repo->getById($company_id);
    if (!$company) {
      return;
    }

    $period_date = sprintf('%04d-%02d-01', $year, $month);

    if (in_array($widget_id, ['sales.gk_ship', 'finance.gk_cash_income', 'finance.gk_result'], TRUE)) {
      $metric = match ($widget_id) {
        'sales.gk_ship' => 'manual.gk_ship',
        'finance.gk_cash_income' => 'manual.gk_cash_income',
        default => 'manual.gk_result',
      };
      $schemas[$widget_id] = $this->buildEnterprisesSchema(
        $metric,
        $period_date,
        $company_repo->getAll(),
        'Показатели по предприятиям ГК (' . sprintf('%02d.%d', $month, $year) . ')',
      );
      return;
    }

    if ($widget_id === 'investments.program') {
      $schemas[$widget_id] = $this->buildInvestmentsProgramSchema($company, $year, $month);
      return;
    }

    if (in_array($widget_id, ['investments.plan_fact', 'finance.reg_expenses'], TRUE)) {
      $schemas[$widget_id] = $this->buildMonthlySeriesSchema(
        $widget_id,
        $company,
        $year,
        'value_money',
        1000000.0,
        'млн ₽',
        $widget_id === 'investments.plan_fact' ? 'Инвестиции: план и факт' : 'Расходы на регистрацию СЗР',
      );
      return;
    }

    if ($widget_id === 'hr.headcount_holding') {
      $schemas[$widget_id] = $this->buildHeadcountHoldingSchema($company, $company_repo->getAll(), $year, $month);
      return;
    }

    if (in_array($widget_id, ['hr.headcount_dynamics', 'hr.interviews', 'hr.documents_processed'], TRUE)) {
      $title = match ($widget_id) {
        'hr.headcount_dynamics' => 'Среднесписочная численность персонала',
        'hr.interviews' => 'Проведено собеседований',
        default => 'Обработано документов',
      };
      $unit = $widget_id === 'hr.headcount_dynamics' ? 'чел.' : 'шт.';
      $schemas[$widget_id] = $this->buildMonthlySeriesSchema(
        $widget_id,
        $company,
        $year,
        'value_units',
        1.0,
        $unit,
        $title,
      );
      return;
    }

    if ($widget_id === 'production.plan_fact') {
      $schemas[$widget_id] = $this->buildMonthlySeriesSchema(
        'manual.production_plan_fact',
        $company,
        $year,
        'value_units',
        1000.0,
        'тыс. ед.',
        'План-факт производства продукции',
      );
      return;
    }

    if ($widget_id === 'production.by_directions') {
      $schemas[$widget_id] = $this->buildProductionDirectionsSchema($company, $year, $month);
      return;
    }

    if (in_array($widget_id, [
      'finance.bdds_month',
      'finance.bdds_cumulative',
      'finance.bdr_month',
      'finance.bdr_cumulative',
    ], TRUE)) {
      $type = str_starts_with($widget_id, 'finance.bdds') ? 'bdds' : 'bdr';
      $scope = str_ends_with($widget_id, '_month') ? 'month' : 'cumulative';
      $schemas[$widget_id] = $this->buildBudgetSchema($company, $year, $month, $type, $scope);
    }
  }

  /**
   * Схема ввода показателей по всем предприятиям Холдинга (manual.gk_*).
   *
   * @return array<string, mixed>
   */
  private function buildEnterprisesSchema(string $metric_code, string $period_date, array $companies, string $title): array {
    $db = \Drupal::database();
    $existing = [];
    $rows_db = $db->select('puls_kpi_metric', 'm')
      ->fields('m', ['company_id', 'dimension_type', 'dimension_id', 'record_type', 'value_money'])
      ->condition('m.metric_code', $metric_code)
      ->condition('m.period_date', $period_date)
      ->condition('m.record_type', ['plan', 'fact'], 'IN')
      ->execute()
      ->fetchAll();

    foreach ($rows_db as $r) {
      $cid_target = (int) $r->dimension_id > 0 ? (int) $r->dimension_id : (int) $r->company_id;
      $existing[$cid_target][(string) $r->record_type] = round(((float) $r->value_money) / 1000000.0, 2);
    }

    $rows = [];
    foreach ($companies as $comp) {
      if ((string) $comp->code === 'jp') {
        continue;
      }
      $cid = (int) $comp->id;
      $rows[] = [
        'row_key' => 'comp_' . $cid,
        'label' => (string) $comp->short_name,
        'period_date' => $period_date,
        'metric_code' => $metric_code,
        'source_system' => 'manual',
        'dimension_type' => 'company',
        'dimension_id' => $cid,
        'sub_key' => '',
        'values' => [
          'plan' => $existing[$cid]['plan'] ?? NULL,
          'fact' => $existing[$cid]['fact'] ?? NULL,
        ],
      ];
    }

    return [
      'title' => $title,
      'instructions' => 'Вводите значения в млн ₽ (или вставьте таблицу из Excel сочетанием Ctrl+C → Ctrl+V).',
      'unit_label' => 'млн ₽',
      'scale_factor' => 1000000.0,
      'columns' => [
        ['key' => 'plan', 'label' => 'План, млн ₽', 'type' => 'money', 'target_field' => 'value_money', 'record_type' => 'plan', 'editable' => TRUE],
        ['key' => 'fact', 'label' => 'Факт, млн ₽', 'type' => 'money', 'target_field' => 'value_money', 'record_type' => 'fact', 'editable' => TRUE],
      ],
      'rows' => $rows,
    ];
  }

  /**
   * Схема ввода помесячного план-факта на 12 месяцев года.
   *
   * @return array<string, mixed>
   */
  private function buildMonthlySeriesSchema(
    string $metric_code,
    object $company,
    int $year,
    string $target_field,
    float $scale,
    string $unit_label,
    string $title,
  ): array {
    $db = \Drupal::database();
    $labels = \Drupal::service('puls_core.context_service')->getMonthLabels();

    $existing = [];
    $rows_db = $db->select('puls_kpi_metric', 'm')
      ->fields('m', ['period_date', 'record_type', $target_field])
      ->condition('m.metric_code', $metric_code)
      ->condition('m.company_id', (int) $company->id)
      ->condition('m.dimension_id', 0)
      ->condition('m.period_date', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)], 'BETWEEN')
      ->condition('m.record_type', ['plan', 'fact'], 'IN')
      ->execute()
      ->fetchAll();

    foreach ($rows_db as $r) {
      $m = (int) substr((string) $r->period_date, 5, 2);
      $existing[$m][(string) $r->record_type] = round(((float) $r->{$target_field}) / $scale, $scale > 1 ? 2 : 0);
    }

    $rows = [];
    for ($m = 1; $m <= 12; $m++) {
      $pd = sprintf('%04d-%02d-01', $year, $m);
      $rows[] = [
        'row_key' => $pd,
        'label' => ($labels[$m] ?? sprintf('%02d', $m)) . ' ' . $year,
        'period_date' => $pd,
        'metric_code' => $metric_code,
        'source_system' => 'manual',
        'dimension_type' => '',
        'dimension_id' => 0,
        'sub_key' => '',
        'values' => [
          'plan' => $existing[$m]['plan'] ?? NULL,
          'fact' => $existing[$m]['fact'] ?? NULL,
        ],
      ];
    }

    $col_type = $target_field === 'value_units' ? 'units' : 'money';
    return [
      'title' => sprintf('%s (%s, %d г.)', $title, $company->short_name, $year),
      'instructions' => 'Вставьте столбцы «План» и «Факт» из Excel (Ctrl+C → Ctrl+V). Единица измерения: ' . $unit_label . '.',
      'unit_label' => $unit_label,
      'scale_factor' => $scale,
      'columns' => [
        ['key' => 'plan', 'label' => 'План, ' . $unit_label, 'type' => $col_type, 'target_field' => $target_field, 'record_type' => 'plan', 'editable' => TRUE],
        ['key' => 'fact', 'label' => 'Факт, ' . $unit_label, 'type' => $col_type, 'target_field' => $target_field, 'record_type' => 'fact', 'editable' => TRUE],
      ],
      'rows' => $rows,
    ];
  }

  /**
   * Схема ручного ввода факта производства по направлениям (план из 1С:ERP, факт вручную).
   *
   * @return array<string, mixed>
   */
  private function buildProductionDirectionsSchema(object $company, int $year, int $month): array {
    $db = \Drupal::database();
    $company_id = (int) $company->id;
    $month_start = sprintf('%04d-%02d-01', $year, $month);
    $month_end = sprintf('%04d-%02d-31', $year, $month);

    // Собираем направления, по которым есть плановые данные ERP или уже введён ручной факт за месяц.
    $erp_ids = $db->select('puls_kpi_metric', 'm')
      ->fields('m', ['dimension_id'])
      ->distinct()
      ->condition('m.metric_code', 'production.by_directions')
      ->condition('m.company_id', $company_id)
      ->condition('m.source_system', 'erp')
      ->condition('m.record_type', 'plan')
      ->condition('m.dimension_id', 0, '>')
      ->execute()
      ->fetchCol();

    $manual_ids = $db->select('puls_kpi_metric', 'm')
      ->fields('m', ['dimension_id'])
      ->distinct()
      ->condition('m.metric_code', 'production.by_directions')
      ->condition('m.company_id', $company_id)
      ->condition('m.source_system', 'manual')
      ->condition('m.record_type', 'fact')
      ->condition('m.period_date', [$month_start, $month_end], 'BETWEEN')
      ->condition('m.dimension_id', 0, '>')
      ->execute()
      ->fetchCol();

    $dir_ids = array_values(array_unique(array_map('intval', array_merge($erp_ids, $manual_ids))));

    if ($dir_ids !== []) {
      $directions = $db->select('puls_direction', 'd')
        ->fields('d', ['id', 'name'])
        ->condition('d.id', $dir_ids, 'IN')
        ->orderBy('d.sort_order', 'ASC')
        ->orderBy('d.name', 'ASC')
        ->execute()
        ->fetchAll();
    }
    else {
      $directions = $db->select('puls_direction', 'd')
        ->fields('d', ['id', 'name'])
        ->condition('d.source_system', 'erp')
        ->condition('d.is_active', 1)
        ->orderBy('d.sort_order', 'ASC')
        ->orderBy('d.name', 'ASC')
        ->execute()
        ->fetchAll();
    }

    // Загружаем агрегированные план (ERP) и факт (ручной ввод) за выбранный месяц.
    $plan_map = [];
    $fact_map = [];
    $metric_rows = $db->select('puls_kpi_metric', 'm')
      ->fields('m', ['dimension_id', 'source_system', 'record_type', 'value_units'])
      ->condition('m.metric_code', 'production.by_directions')
      ->condition('m.company_id', $company_id)
      ->condition('m.period_date', [$month_start, $month_end], 'BETWEEN')
      ->condition('m.dimension_id', 0, '>')
      ->execute()
      ->fetchAll();

    foreach ($metric_rows as $r) {
      $did = (int) $r->dimension_id;
      $val = (float) $r->value_units;
      if ((string) $r->source_system === 'erp' && (string) $r->record_type === 'plan') {
        $plan_map[$did] = ($plan_map[$did] ?? 0.0) + $val;
      }
      elseif ((string) $r->source_system === 'manual' && (string) $r->record_type === 'fact') {
        $fact_map[$did] = ($fact_map[$did] ?? 0.0) + $val;
      }
    }

    $rows = [];
    foreach ($directions as $dir) {
      $did = (int) $dir->id;
      $rows[] = [
        'row_key' => 'dir_' . $did,
        'label' => (string) $dir->name,
        'period_date' => $month_start,
        'metric_code' => 'production.by_directions',
        'source_system' => 'manual',
        'dimension_type' => 'direction',
        'dimension_id' => $did,
        'sub_key' => '',
        'values' => [
          'plan' => isset($plan_map[$did]) ? round($plan_map[$did], 0) : NULL,
          'fact' => isset($fact_map[$did]) ? round($fact_map[$did], 0) : NULL,
        ],
      ];
    }

    return [
      'title' => sprintf('Производство по направлениям (%s, %02d.%d)', $company->short_name, $month, $year),
      'instructions' => 'План (в шт.) загружается из 1С:ERP; фактические объёмы введите вручную или вставьте из Excel (Ctrl+C → Ctrl+V).',
      'unit_label' => 'шт.',
      'scale_factor' => 1.0,
      'columns' => [
        ['key' => 'plan', 'label' => 'План (1С), шт.', 'type' => 'units', 'target_field' => 'value_units', 'record_type' => 'plan', 'editable' => FALSE],
        ['key' => 'fact', 'label' => 'Факт, шт.', 'type' => 'units', 'target_field' => 'value_units', 'record_type' => 'fact', 'editable' => TRUE],
      ],
      'rows' => $rows,
    ];
  }

  /**
   * Схема ввода инвестпроектов на выбранный месяц (investments.program).
   *
   * @return array<string, mixed>
   */
  private function buildInvestmentsProgramSchema(object $company, int $year, int $month): array {
    $db = \Drupal::database();
    $pd = sprintf('%04d-%02d-01', $year, $month);
    $existing = [];
    $rows_db = $db->select('puls_kpi_metric', 'm')
      ->fields('m', ['dimension_id', 'record_type', 'value_money'])
      ->condition('m.metric_code', 'investments.program')
      ->condition('m.company_id', (int) $company->id)
      ->condition('m.period_date', $pd)
      ->condition('m.record_type', ['plan', 'fact'], 'IN')
      ->execute()
      ->fetchAll();

    foreach ($rows_db as $r) {
      $existing[(int) $r->dimension_id][(string) $r->record_type] = round(((float) $r->value_money) / 1000000.0, 2);
    }

    $rows = [];
    foreach (InvestmentsDataService::PROJECTS as $did => $label) {
      $rows[] = [
        'row_key' => 'proj_' . $did,
        'label' => $label,
        'period_date' => $pd,
        'metric_code' => 'investments.program',
        'source_system' => 'manual',
        'dimension_type' => 'invest_project',
        'dimension_id' => $did,
        'sub_key' => '',
        'values' => [
          'plan' => $existing[$did]['plan'] ?? NULL,
          'fact' => $existing[$did]['fact'] ?? NULL,
        ],
      ];
    }

    return [
      'title' => sprintf('Инвестиционная программа (%s, %02d.%d)', $company->short_name, $month, $year),
      'instructions' => 'Укажите план и факт финансирования за месяц по направлениям в млн ₽.',
      'unit_label' => 'млн ₽',
      'scale_factor' => 1000000.0,
      'columns' => [
        ['key' => 'plan', 'label' => 'План, млн ₽', 'type' => 'money', 'target_field' => 'value_money', 'record_type' => 'plan', 'editable' => TRUE],
        ['key' => 'fact', 'label' => 'Факт, млн ₽', 'type' => 'money', 'target_field' => 'value_money', 'record_type' => 'fact', 'editable' => TRUE],
      ],
      'rows' => $rows,
    ];
  }

  /**
   * Схема ввода численности по предприятиям ГК (hr.headcount_holding).
   *
   * @return array<string, mixed>
   */
  private function buildHeadcountHoldingSchema(object $gk_company, array $companies, int $year, int $month): array {
    $db = \Drupal::database();
    $pd = sprintf('%04d-%02d-01', $year, $month);
    $existing = [];
    $rows_db = $db->select('puls_kpi_metric', 'm')
      ->fields('m', ['dimension_id', 'record_type', 'value_units'])
      ->condition('m.metric_code', 'hr.headcount_holding')
      ->condition('m.company_id', (int) $gk_company->id)
      ->condition('m.dimension_type', 'company')
      ->condition('m.period_date', $pd)
      ->condition('m.record_type', ['plan', 'fact'], 'IN')
      ->execute()
      ->fetchAll();

    foreach ($rows_db as $r) {
      $existing[(int) $r->dimension_id][(string) $r->record_type] = round((float) $r->value_units, 0);
    }

    $rows = [];
    foreach ($companies as $comp) {
      if (!in_array((string) $comp->code, ['td', 'ah', 'sm', 'st', 'lb', 'ev'], TRUE)) {
        continue;
      }
      $cid = (int) $comp->id;
      $rows[] = [
        'row_key' => 'hc_' . $cid,
        'label' => (string) $comp->short_name,
        'period_date' => $pd,
        'metric_code' => 'hr.headcount_holding',
        'source_system' => 'manual',
        'dimension_type' => 'company',
        'dimension_id' => $cid,
        'sub_key' => '',
        'values' => [
          'plan' => $existing[$cid]['plan'] ?? NULL,
          'fact' => $existing[$cid]['fact'] ?? NULL,
        ],
      ];
    }

    return [
      'title' => sprintf('Численность по предприятиям ГК (%02d.%d)', $month, $year),
      'instructions' => 'Укажите штатную (план) и фактическую численность по предприятиям в чел.',
      'unit_label' => 'чел.',
      'scale_factor' => 1.0,
      'columns' => [
        ['key' => 'plan', 'label' => 'План, чел.', 'type' => 'units', 'target_field' => 'value_units', 'record_type' => 'plan', 'editable' => TRUE],
        ['key' => 'fact', 'label' => 'Факт, чел.', 'type' => 'units', 'target_field' => 'value_units', 'record_type' => 'fact', 'editable' => TRUE],
      ],
      'rows' => $rows,
    ];
  }

  /**
   * Схема ввода статей БДДС / БДР (за месяц в value_money_extra или нарастающим в value_money).
   *
   * @return array<string, mixed>
   */
  private function buildBudgetSchema(object $company, int $year, int $month, string $type, string $scope): array {
    $db = \Drupal::database();
    $dict_table = $type === 'bdds' ? 'puls_bdds_item' : 'puls_bdr_item';
    $metric_code = $type === 'bdds' ? 'manual.bdds' : 'manual.bdr';
    $target_field = $scope === 'month' ? 'value_money_extra' : 'value_money';
    $pd = sprintf('%04d-%02d-01', $year, $month);

    $existing = [];
    $rows_db = $db->select('puls_kpi_metric', 'm')
      ->fields('m', ['dimension_id', 'record_type', $target_field])
      ->condition('m.metric_code', $metric_code)
      ->condition('m.company_id', (int) $company->id)
      ->condition('m.period_date', $pd)
      ->condition('m.record_type', ['plan', 'fact'], 'IN')
      ->execute()
      ->fetchAll();

    $has_std_data = FALSE;
    foreach ($rows_db as $r) {
      $val = round((float) $r->{$target_field}, 0);
      if (abs($val) > 0.0001) {
        $existing[(int) $r->dimension_id][(string) $r->record_type] = $val;
        $has_std_data = TRUE;
      }
    }
    $existing_ids = array_keys($existing);

    $raw_items = $db->select($dict_table, 'b')
      ->fields('b', ['id', 'parent_id', 'name', 'sort_order'])
      ->condition('b.is_active', 1)
      ->orderBy('b.sort_order', 'ASC')
      ->orderBy('b.id', 'ASC')
      ->execute()
      ->fetchAll();

    $by_id = [];
    foreach ($raw_items as $item) {
      $by_id[(int) $item->id] = $item;
    }

    $by_parent = [];
    foreach ($raw_items as $item) {
      $pid = (int) $item->parent_id;
      if ($pid > 0 && !isset($by_id[$pid])) {
        $pid = 0;
      }
      $by_parent[$pid][] = $item;
    }

    $tree_items = [];
    $visited = [];
    $walk = function (int $pid, int $indent) use (&$walk, &$tree_items, &$visited, $by_parent): void {
      foreach ($by_parent[$pid] ?? [] as $node) {
        $nid = (int) $node->id;
        if (isset($visited[$nid])) {
          continue;
        }
        $visited[$nid] = TRUE;
        $has_children = !empty($by_parent[$nid]);
        $tree_items[] = [
          'id' => $nid,
          'parent_id' => $pid,
          'name' => (string) $node->name,
          'indent' => $indent,
          'is_group' => $indent === 0 || $has_children,
        ];
        if ($has_children) {
          $walk($nid, $indent + 1);
        }
      }
    };
    $walk(0, 0);

    $initial_visible_map = array_flip($this->expandWithAncestors($existing_ids, $by_id));

    $rows = [];
    foreach ($tree_items as $item) {
      $did = $item['id'];
      $pid = $item['parent_id'];
      $rows[] = [
        'row_key' => $type . '_' . $did,
        'label' => $item['name'],
        'indent' => $item['indent'],
        'is_group' => $item['is_group'],
        'parent_key' => $pid > 0 ? ($type . '_' . $pid) : '',
        'initial_visible' => isset($initial_visible_map[$did]),
        'period_date' => $pd,
        'metric_code' => $metric_code,
        'source_system' => 'manual',
        'dimension_type' => $type . '_item',
        'dimension_id' => $did,
        'sub_key' => '',
        'values' => [
          'plan' => $existing[$did]['plan'] ?? NULL,
          'fact' => $existing[$did]['fact'] ?? NULL,
        ],
      ];
    }

    $active_ids = array_keys($by_id);
    $prev = $this->findPreviousBudgetItemIds($metric_code, (int) $company->id, $pd, $scope, $active_ids);
    $prev_expanded_map = array_flip($this->expandWithAncestors($prev['ids'], $by_id));
    $previous_row_keys = [];
    foreach ($tree_items as $item) {
      if (isset($prev_expanded_map[$item['id']])) {
        $previous_row_keys[] = $type . '_' . $item['id'];
      }
    }

    $title_prefix = match ($type . '_' . $scope) {
      'bdds_month' => 'БДДС за месяц',
      'bdds_cumulative' => 'БДДС нарастающим итогом',
      'bdr_month' => 'БДР за месяц',
      default => 'БДР нарастающим итогом',
    };

    $schema = [
      'title' => sprintf('%s (%02d.%d, %s)', $title_prefix, $month, $year, $company->short_name),
      'instructions' => 'Добавьте нужные показатели из справочника или скопируйте состав прошлого периода. Поддерживается вставка столбцов «План» и «Факт» из Excel (Ctrl+C → Ctrl+V).',
      'unit_label' => 'тыс. ₽',
      'scale_factor' => 1.0,
      'show_totals' => FALSE,
      'dynamic_rows' => TRUE,
      'previous_row_keys' => $previous_row_keys,
      'previous_period_label' => $prev['label'],
      'columns' => [
        ['key' => 'plan', 'label' => 'План, тыс. ₽', 'type' => 'money', 'target_field' => $target_field, 'record_type' => 'plan', 'editable' => TRUE],
        ['key' => 'fact', 'label' => 'Факт, тыс. ₽', 'type' => 'money', 'target_field' => $target_field, 'record_type' => 'fact', 'editable' => TRUE],
      ],
      'rows' => $rows,
    ];

    if ($type === 'bdr') {
      /** @var \Drupal\puls_widgets\Manual\ManualMetricGridService $manual_grid */
      $manual_grid = \Drupal::service('puls_widgets.manual_grid');
      $saved_sheet = $manual_grid->loadSheet('manual.bdr_sheet', (int) $company->id, $pd, $scope);
      $prev_sheet = $manual_grid->loadPreviousSheetTemplate('manual.bdr_sheet', (int) $company->id, $pd, $scope);
      $active_mode = ($saved_sheet !== NULL || (!$has_std_data && $manual_grid->hasAnySheetForCompany('manual.bdr_sheet', (int) $company->id)))
        ? 'sheet'
        : 'grid';

      $schema['supports_sheet'] = TRUE;
      $schema['sheet_config'] = [
        'metric_code' => 'manual.bdr_sheet',
        'record_type' => $scope,
        'period_date' => $pd,
        'active_mode' => $active_mode,
        'has_saved_sheet' => $saved_sheet !== NULL,
        'sheet' => $saved_sheet,
        'previous_sheet' => $prev_sheet,
      ];
    }

    return $schema;
  }

  /**
   * Дополняет список идентификаторов статей их родительскими узлами до корня.
   *
   * @param array<int, int> $ids
   * @param array<int, object> $by_id
   *
   * @return array<int, int>
   */
  private function expandWithAncestors(array $ids, array $by_id): array {
    $result = [];
    foreach ($ids as $id) {
      $curr = (int) $id;
      $guard = [];
      while ($curr > 0 && isset($by_id[$curr]) && !isset($guard[$curr])) {
        $guard[$curr] = TRUE;
        $result[$curr] = TRUE;
        $curr = (int) $by_id[$curr]->parent_id;
      }
    }
    return array_keys($result);
  }

  /**
   * Находит состав активных статей из соседнего среза этого же месяца или прошлого периода.
   *
   * @param array<int, int> $active_ids
   *
   * @return array{ids: array<int, int>, label: string}
   */
  private function findPreviousBudgetItemIds(
    string $metric_code,
    int $company_id,
    string $period_date,
    string $scope,
    array $active_ids,
  ): array {
    if ($active_ids === []) {
      return ['ids' => [], 'label' => ''];
    }

    $db = \Drupal::database();
    $year = (int) substr($period_date, 0, 4);
    $month = (int) substr($period_date, 5, 2);
    $other_field = $scope === 'month' ? 'value_money' : 'value_money_extra';

    $other_ids = $db->query(
      "SELECT DISTINCT dimension_id
       FROM {puls_kpi_metric}
       WHERE metric_code = :mc
         AND company_id = :cid
         AND period_date = :pd
         AND record_type IN ('plan', 'fact')
         AND ABS({$other_field}) > 0.0001",
      [':mc' => $metric_code, ':cid' => $company_id, ':pd' => $period_date],
    )->fetchCol();

    $other_ids = array_values(array_intersect(array_map('intval', $other_ids), $active_ids));
    if ($other_ids !== []) {
      $label = $scope === 'cumulative'
        ? sprintf('из «За месяц» (%02d.%d)', $month, $year)
        : sprintf('из «Нарастающий» (%02d.%d)', $month, $year);
      return ['ids' => $other_ids, 'label' => $label];
    }

    $prev_date = $db->query(
      "SELECT period_date
       FROM {puls_kpi_metric}
       WHERE metric_code = :mc
         AND company_id = :cid
         AND period_date < :pd
         AND record_type IN ('plan', 'fact')
         AND (ABS(value_money) > 0.0001 OR ABS(value_money_extra) > 0.0001)
       ORDER BY period_date DESC
       LIMIT 1",
      [':mc' => $metric_code, ':cid' => $company_id, ':pd' => $period_date],
    )->fetchField();

    if (!$prev_date) {
      return ['ids' => [], 'label' => ''];
    }

    $prev_ids = $db->query(
      "SELECT DISTINCT dimension_id
       FROM {puls_kpi_metric}
       WHERE metric_code = :mc
         AND company_id = :cid
         AND period_date = :pd
         AND record_type IN ('plan', 'fact')
         AND (ABS(value_money) > 0.0001 OR ABS(value_money_extra) > 0.0001)",
      [':mc' => $metric_code, ':cid' => $company_id, ':pd' => (string) $prev_date],
    )->fetchCol();

    $prev_ids = array_values(array_intersect(array_map('intval', $prev_ids), $active_ids));
    if ($prev_ids === []) {
      return ['ids' => [], 'label' => ''];
    }

    return [
      'ids' => $prev_ids,
      'label' => 'за ' . substr((string) $prev_date, 0, 7),
    ];
  }

}
