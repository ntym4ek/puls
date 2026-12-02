<?php

declare(strict_types=1);

namespace Drupal\puls_lineage\Analyzer;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: построитель детальной разбивки источников по частям виджета">
// Назначение: формирует таблицу «Откуда берутся данные по каждой части виджета» (План, Факт,
// Контракты, Лист Excel, Оперативный реестр).
// В отличие от общей сводки по таблицам, выполняет точечный агрегирующий запрос GROUP BY
// по каждой задействованной витрине БД с учётом реальных фильтров виджета (company_id,
// flow_dir, domain, metric_code, record_type, диапазон дат) и разделяет:
// - ручной ввод (is_manual = 1, source_system = 'manual', record_type = 'sheet'): показывает
//   признак редактора «Ввод», дату обновления, а также предупреждает, если source_system='erp'
//   перекрыт флагом is_manual = 1;
// - импорт 1С (is_manual = 0, erp / buh): подбирает конкретный поток ImportStreamRegistry
//   именно для этого среза с учётом предприятия (без чужих потоков) и последнего файла из лога.
//</editor-fold>

/**
 * Построитель детальной разбивки источников данных по логическим частям виджета.
 */
final class SourceBreakdownBuilder {

  /**
   * Человекочитаемые названия доменов витрины puls_trade_production.
   *
   * @var array<string, string>
   */
  private const DOMAIN_LABELS = [
    'ship' => 'Отгрузка и выручка',
    'prod' => 'Производство',
    'prod_client' => 'Производство по заказчикам',
    'prod_plan' => 'Суточный план производства',
  ];

  /**
   * Человекочитаемые названия типов записей.
   *
   * @var array<string, string>
   */
  private const RECORD_TYPE_LABELS = [
    'plan' => 'План',
    'fact' => 'Факт',
    'deal' => 'Контракты к отгрузке',
    'sheet' => 'Таблица из Excel',
    'month' => 'За месяц (таблица Excel)',
    'cumulative' => 'Нарастающий итог (таблица Excel)',
  ];

  /**
   * Специализированные операционные реестры и их колонки даты.
   *
   * @var array<string, array{part: string, date_col: ?string, company_col: bool, origin_kind: string, origin_label: string}>
   */
  private const REGISTRY_SPECS = [
    'puls_debt_realization' => [
      'part' => 'Реестр дебиторской задолженности по УПД',
      'date_col' => 'doc_date',
      'company_col' => TRUE,
      'origin_kind' => 'erp',
      'origin_label' => '1С:ERP',
    ],
    'puls_bank_doc' => [
      'part' => 'Реестр банковских выписок и остатков',
      'date_col' => 'doc_date',
      'company_col' => FALSE,
      'origin_kind' => '1c',
      'origin_label' => '1С (выписки)',
    ],
    'puls_remains' => [
      'part' => 'Партионные складские остатки',
      'date_col' => 'record_date',
      'company_col' => TRUE,
      'origin_kind' => 'erp',
      'origin_label' => '1С:ERP',
    ],
    'puls_analog_price' => [
      'part' => 'Цены производителей КНР и логистика',
      'date_col' => 'record_date',
      'company_col' => FALSE,
      'origin_kind' => 'erp',
      'origin_label' => '1С:ERP',
    ],
    'puls_currency_rate' => [
      'part' => 'Курсы валют (CNY / USD)',
      'date_col' => 'rate_date',
      'company_col' => FALSE,
      'origin_kind' => 'cbr',
      'origin_label' => '1С + ЦБ РФ',
    ],
    'puls_registration' => [
      'part' => 'Реестр свидетельств СЗР',
      'date_col' => 'date_from',
      'company_col' => FALSE,
      'origin_kind' => 'erp',
      'origin_label' => '1С:ERP',
    ],
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly ImportLineageMap $importMap,
  ) {}

  /**
   * Строит разбивку источников по частям виджета на основе анализа SQL и состояния БД.
   *
   * @param array<string, mixed> $analyzed
   * @param array<int, int> $company_ids
   * @param array<int, string> $company_codes
   * @param array<string, mixed> $period
   * @param array<string, mixed>|null $manual_schema
   *
   * @return array<int, array<string, mixed>>
   */
  public function build(
    array $analyzed,
    array $company_ids,
    array $company_codes,
    array $period,
    ?array $manual_schema,
    bool $editable_flag,
  ): array {
    $items = [];
    $queries = $analyzed['queries'] ?? [];

    foreach ($analyzed['fact_tables'] ?? [] as $tbl_info) {
      $table = (string) ($tbl_info['table'] ?? '');
      if ($table === '') {
        continue;
      }

      [$date_from, $date_to] = $this->resolveTableDateRange($table, $queries, $period);
      $selectors = $tbl_info['selectors'] ?? [];
      $eff_cids = !empty($selectors['company_ids'])
        ? array_values(array_unique(array_map('intval', $selectors['company_ids'])))
        : $company_ids;

      if ($table === 'puls_cash_flow') {
        $items = array_merge($items, $this->inspectCashFlow($selectors, $eff_cids, $company_codes, $date_from, $date_to, $manual_schema, $editable_flag));
      }
      elseif ($table === 'puls_trade_production') {
        $items = array_merge($items, $this->inspectTradeProduction($selectors, $eff_cids, $company_codes, $date_from, $date_to, $manual_schema, $editable_flag));
      }
      elseif ($table === 'puls_kpi_metric') {
        $items = array_merge($items, $this->inspectKpiMetric($selectors, $eff_cids, $company_codes, $date_from, $date_to, $manual_schema, $editable_flag));
      }
      elseif (isset(self::REGISTRY_SPECS[$table])) {
        $entry = $this->inspectRegistryTable($table, $eff_cids, $company_codes, $date_from, $date_to);
        if ($entry !== NULL) {
          $items[] = $entry;
        }
      }
    }

    return $items;
  }

  /**
   * Разбивка для витрины ДДС (puls_cash_flow).
   *
   * @return array<int, array<string, mixed>>
   */
  private function inspectCashFlow(
    array $selectors,
    array $company_ids,
    array $company_codes,
    string $date_from,
    string $date_to,
    ?array $manual_schema,
    bool $editable_flag,
  ): array {
    if ($company_ids === []) {
      return [];
    }

    $query = $this->database->select('puls_cash_flow', 'cf')
      ->fields('cf', ['flow_dir', 'record_type', 'source_system', 'is_manual'])
      ->condition('cf.company_id', $company_ids, 'IN')
      ->condition('cf.record_date', '', '<>')
      ->condition('cf.record_date', [$date_from, $date_to], 'BETWEEN');

    if (!empty($selectors['flow_dir'])) {
      $query->condition('cf.flow_dir', $selectors['flow_dir'], 'IN');
    }
    if (!empty($selectors['record_type'])) {
      $query->condition('cf.record_type', $selectors['record_type'], 'IN');
    }

    $query->addExpression('COUNT(*)', 'cnt');
    $query->addExpression('MIN(cf.record_date)', 'min_d');
    $query->addExpression('MAX(cf.record_date)', 'max_d');
    $query->groupBy('cf.flow_dir');
    $query->groupBy('cf.record_type');
    $query->groupBy('cf.source_system');
    $query->groupBy('cf.is_manual');
    $query->orderBy('cf.record_type', 'DESC');
    $query->orderBy('cf.flow_dir', 'ASC');
    $query->orderBy('cf.is_manual', 'DESC');

    $items = [];
    foreach ($query->execute() as $row) {
      $flow_dir = (string) $row->flow_dir;
      $rt = (string) $row->record_type;
      $src = (string) $row->source_system;
      $is_manual = (int) $row->is_manual === 1;

      $dir_label = $flow_dir === 'out' ? 'Расход ДС' : 'Приход ДС';
      $rt_label = self::RECORD_TYPE_LABELS[$rt] ?? $rt;
      $part_label = sprintf('%s (%s)', $rt_label, $dir_label);

      $origin_kind = $is_manual ? 'manual' : ($src ?: '1c');
      $origin_label = $this->formatOriginLabel($origin_kind);

      $db_filters = [
        'flow_dir=' . $flow_dir,
        'record_type=' . $rt,
        'is_manual=' . ($is_manual ? '1' : '0'),
      ];
      if ($src !== '') {
        $db_filters[] = 'source_system=' . $src;
      }

      $streams = [];
      if ($is_manual) {
        $mechanism = $this->describeManualMechanism($manual_schema, $editable_flag, $src);
      }
      else {
        $streams = $this->importMap->findStreamsForSlice(
          'puls_cash_flow',
          [
            'flow_dir' => [$flow_dir],
            'source_system' => $src !== '' ? [$src] : [],
          ],
          $company_codes,
        );
        $mechanism = $streams !== []
          ? 'Автоматический импорт 1С (не перезаписывает строки с is_manual = 1).'
          : 'Данные загружены из дампа / миграции (активный поток 1С не сопоставлен).';
      }

      $items[] = [
        'part_label' => $part_label,
        'origin_kind' => $origin_kind,
        'origin_label' => $origin_label,
        'table' => 'puls_cash_flow',
        'db_filters' => $db_filters,
        'records_count' => (int) $row->cnt,
        'date_from' => $this->formatDate((string) $row->min_d),
        'date_to' => $this->formatDate((string) $row->max_d),
        'updated_formatted' => '—',
        'mechanism' => $mechanism,
        'streams' => $streams,
      ];
    }

    return $items;
  }

  /**
   * Разбивка для витрины отгрузок и производства (puls_trade_production).
   *
   * @return array<int, array<string, mixed>>
   */
  private function inspectTradeProduction(
    array $selectors,
    array $company_ids,
    array $company_codes,
    string $date_from,
    string $date_to,
    ?array $manual_schema,
    bool $editable_flag,
  ): array {
    if ($company_ids === []) {
      return [];
    }

    $query = $this->database->select('puls_trade_production', 'tp')
      ->fields('tp', ['domain', 'record_type', 'source_system', 'is_manual'])
      ->condition('tp.company_id', $company_ids, 'IN')
      ->condition('tp.record_date', '', '<>')
      ->condition('tp.record_date', [$date_from, $date_to], 'BETWEEN');

    if (!empty($selectors['domain'])) {
      $query->condition('tp.domain', $selectors['domain'], 'IN');
    }
    if (!empty($selectors['record_type'])) {
      $query->condition('tp.record_type', $selectors['record_type'], 'IN');
    }

    $query->addExpression('COUNT(*)', 'cnt');
    $query->addExpression('MIN(tp.record_date)', 'min_d');
    $query->addExpression('MAX(tp.record_date)', 'max_d');
    $query->groupBy('tp.domain');
    $query->groupBy('tp.record_type');
    $query->groupBy('tp.source_system');
    $query->groupBy('tp.is_manual');
    $query->orderBy('tp.domain', 'ASC');
    $query->orderBy('tp.record_type', 'DESC');
    $query->orderBy('tp.is_manual', 'DESC');

    $items = [];
    foreach ($query->execute() as $row) {
      $domain = (string) $row->domain;
      $rt = (string) $row->record_type;
      $src = (string) $row->source_system;
      $is_manual = (int) $row->is_manual === 1;

      $domain_label = self::DOMAIN_LABELS[$domain] ?? $domain;
      $rt_label = self::RECORD_TYPE_LABELS[$rt] ?? $rt;
      $part_label = sprintf('%s (%s)', $rt_label, $domain_label);

      $origin_kind = $is_manual ? 'manual' : ($src ?: '1c');
      $origin_label = $this->formatOriginLabel($origin_kind);

      $db_filters = [
        'domain=' . $domain,
        'record_type=' . $rt,
        'is_manual=' . ($is_manual ? '1' : '0'),
      ];
      if ($src !== '') {
        $db_filters[] = 'source_system=' . $src;
      }

      $streams = [];
      if ($is_manual) {
        $mechanism = $this->describeManualMechanism($manual_schema, $editable_flag, $src);
      }
      else {
        $streams = $this->importMap->findStreamsForSlice(
          'puls_trade_production',
          [
            'domain' => [$domain],
            'source_system' => $src !== '' ? [$src] : [],
          ],
          $company_codes,
        );
        $mechanism = $streams !== []
          ? 'Автоматический импорт 1С (не перезаписывает строки с is_manual = 1).'
          : 'Данные загружены из дампа / миграции (активный поток 1С не сопоставлен).';
      }

      $items[] = [
        'part_label' => $part_label,
        'origin_kind' => $origin_kind,
        'origin_label' => $origin_label,
        'table' => 'puls_trade_production',
        'db_filters' => $db_filters,
        'records_count' => (int) $row->cnt,
        'date_from' => $this->formatDate((string) $row->min_d),
        'date_to' => $this->formatDate((string) $row->max_d),
        'updated_formatted' => '—',
        'mechanism' => $mechanism,
        'streams' => $streams,
      ];
    }

    return $items;
  }

  /**
   * Разбивка для универсальной витрины метрик (puls_kpi_metric).
   *
   * @return array<int, array<string, mixed>>
   */
  private function inspectKpiMetric(
    array $selectors,
    array $company_ids,
    array $company_codes,
    string $date_from,
    string $date_to,
    ?array $manual_schema,
    bool $editable_flag,
  ): array {
    if ($company_ids === [] || empty($selectors['metric_code'])) {
      return [];
    }

    $query = $this->database->select('puls_kpi_metric', 'm')
      ->fields('m', ['metric_code', 'record_type', 'source_system', 'dimension_type'])
      ->condition('m.company_id', $company_ids, 'IN')
      ->condition('m.metric_code', $selectors['metric_code'], 'IN')
      ->condition('m.period_date', [$date_from, $date_to], 'BETWEEN');

    if (!empty($selectors['record_type'])) {
      $query->condition('m.record_type', $selectors['record_type'], 'IN');
    }

    $query->addExpression('COUNT(*)', 'cnt');
    $query->addExpression('MIN(m.period_date)', 'min_d');
    $query->addExpression('MAX(m.period_date)', 'max_d');
    $query->addExpression('MAX(m.updated_at)', 'last_upd');
    $query->groupBy('m.metric_code');
    $query->groupBy('m.record_type');
    $query->groupBy('m.source_system');
    $query->groupBy('m.dimension_type');
    $query->orderBy('m.metric_code', 'ASC');
    $query->orderBy('m.record_type', 'DESC');
    $query->orderBy('m.source_system', 'ASC');

    $items = [];
    foreach ($query->execute() as $row) {
      $metric = (string) $row->metric_code;
      $rt = (string) $row->record_type;
      $src = (string) $row->source_system;
      $dim_type = (string) $row->dimension_type;
      $last_upd = (int) $row->last_upd;

      $is_sheet = $rt === 'sheet' || $dim_type === 'sheet';
      $is_manual = $is_sheet || $src === 'manual';

      $rt_label = self::RECORD_TYPE_LABELS[$rt] ?? $rt;
      $part_label = sprintf('%s (%s)', $rt_label, $metric);

      $origin_kind = $is_manual ? 'manual' : ($src ?: '1c');
      $origin_label = $is_sheet ? 'Таблица Excel (вручную)' : $this->formatOriginLabel($origin_kind);

      $db_filters = [
        'metric_code=' . $metric,
        'record_type=' . $rt,
        'source_system=' . $src,
      ];
      if ($dim_type !== '') {
        $db_filters[] = 'dimension_type=' . $dim_type;
      }

      $streams = [];
      if ($is_manual) {
        $mechanism = $is_sheet
          ? 'Вставка произвольной таблицы целиком из Excel через модальный редактор «Ввод» (режим листа).'
          : $this->describeManualMechanism($manual_schema, $editable_flag, 'manual');
      }
      else {
        $streams = $this->importMap->findStreamsForSlice(
          'puls_kpi_metric',
          [
            'metric_code' => [$metric],
            'source_system' => $src !== '' ? [$src] : [],
          ],
          $company_codes,
        );
        $mechanism = $streams !== []
          ? 'Автоматический импорт 1С в витрину puls_kpi_metric.'
          : 'Данные загружены из дампа / миграции в витрину puls_kpi_metric.';
      }

      $items[] = [
        'part_label' => $part_label,
        'origin_kind' => $origin_kind,
        'origin_label' => $origin_label,
        'table' => 'puls_kpi_metric',
        'db_filters' => $db_filters,
        'records_count' => (int) $row->cnt,
        'date_from' => $this->formatDate((string) $row->min_d),
        'date_to' => $this->formatDate((string) $row->max_d),
        'updated_formatted' => $last_upd > 0 ? date('d.m.Y H:i', $last_upd) : '—',
        'mechanism' => $mechanism,
        'streams' => $streams,
      ];
    }

    return $items;
  }

  /**
   * Сводка по специализированному реестру БД.
   *
   * @return array<string, mixed>|null
   */
  private function inspectRegistryTable(
    string $table,
    array $company_ids,
    array $company_codes,
    string $date_from,
    string $date_to,
  ): ?array {
    $spec = self::REGISTRY_SPECS[$table] ?? NULL;
    if ($spec === NULL) {
      return NULL;
    }

    $query = $this->database->select($table, 'r');
    if ($spec['company_col'] && $company_ids !== []) {
      $query->condition('r.company_id', $company_ids, 'IN');
    }
    $date_col = $spec['date_col'];
    $query->addExpression('COUNT(*)', 'cnt');
    if ($date_col !== NULL) {
      $query->addExpression('MIN(r.' . $date_col . ')', 'min_d');
      $query->addExpression('MAX(r.' . $date_col . ')', 'max_d');
    }

    $row = $query->execute()->fetchObject();
    if (!$row) {
      return NULL;
    }

    $streams = $this->importMap->findStreamsForSlice($table, [], $company_codes);
    $mechanism = 'Специализированный реестр БД (наполняется из потока 1С).';
    if ($table === 'puls_currency_rate') {
      $mechanism = 'Курсы загружаются из 1С (scrum_td_manufacturers_*.json) и автоматически догружаются из XML API ЦБ РФ на текущую дату.';
    }

    return [
      'part_label' => $spec['part'],
      'origin_kind' => $spec['origin_kind'],
      'origin_label' => $spec['origin_label'],
      'table' => $table,
      'db_filters' => $spec['company_col'] && $company_ids !== [] ? ['company_id IN (' . implode(',', $company_ids) . ')'] : [],
      'records_count' => (int) $row->cnt,
      'date_from' => $date_col !== NULL && !empty($row->min_d) ? $this->formatDate((string) $row->min_d) : '—',
      'date_to' => $date_col !== NULL && !empty($row->max_d) ? $this->formatDate((string) $row->max_d) : '—',
      'updated_formatted' => '—',
      'mechanism' => $mechanism,
      'streams' => $streams,
    ];
  }

  /**
   * Определяет диапазон дат из SQL-запросов конкретной таблицы (или берёт весь отчётный год).
   *
   * @param array<int, array<string, mixed>> $queries
   * @param array<string, mixed> $period
   *
   * @return array{0: string, 1: string}
   */
  private function resolveTableDateRange(string $table, array $queries, array $period): array {
    $dates = [];
    foreach ($queries as $q) {
      if (!in_array($table, $q['primary_tables'] ?? [], TRUE)) {
        continue;
      }
      foreach ($q['selectors']['dates'] ?? [] as $d) {
        if (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}/', $d)) {
          $dates[] = substr($d, 0, 10);
        }
      }
    }

    if (count($dates) >= 2) {
      sort($dates);
      return [$dates[0], $dates[count($dates) - 1]];
    }

    $year = (int) ($period['year'] ?? date('Y'));
    return [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)];
  }

  /**
   * Формирует пояснение о механизме попадания ручных строк в БД.
   *
   * @param array<string, mixed>|null $manual_schema
   */
  private function describeManualMechanism(?array $manual_schema, bool $editable_flag, string $raw_source): string {
    $parts = [];
    if ($manual_schema !== NULL) {
      $cols = [];
      foreach ($manual_schema['columns'] ?? [] as $col) {
        if (!empty($col['editable'])) {
          $cols[] = (string) ($col['label'] ?? $col['key'] ?? '');
        }
      }
      $cols_text = $cols !== [] ? ' (колонки: ' . implode(', ', $cols) . ')' : '';
      $parts[] = 'Внесено через кнопку «Ввод» (табличный редактор Excel)' . $cols_text . '.';
    }
    elseif ($editable_flag) {
      $parts[] = 'Флаг редактируемости включён, но для текущего контекста/таблицы схема кнопки «Ввод» не активна — строки перенесены миграцией из D7 или внесены напрямую в БД.';
    }
    else {
      $parts[] = 'Защищённые ручные строки (is_manual = 1, не перезаписываются импортом 1С). Кнопка «Ввод» для этого виджета отключена — данные перенесены из D7 или внесены напрямую в БД.';
    }

    if ($raw_source !== '' && $raw_source !== 'manual') {
      $parts[] = sprintf('В колонке source_system указано «%s», но приоритет у флага is_manual = 1.', $raw_source);
    }

    return implode(' ', $parts);
  }

  private function formatOriginLabel(string $kind): string {
    return match ($kind) {
      'erp' => '1С:ERP',
      'buh' => '1С:Бухгалтерия',
      'manual' => 'Ручной ввод',
      'cbr' => '1С + ЦБ РФ',
      default => '1С',
    };
  }

  private function formatDate(string $iso): string {
    $iso = trim($iso);
    if ($iso === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $iso)) {
      return '—';
    }
    $ts = strtotime(substr($iso, 0, 10));
    return $ts !== FALSE ? date('d.m.Y', $ts) : $iso;
  }

}
