<?php

declare(strict_types=1);

namespace Drupal\puls_lineage\Analyzer;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: анализатор перехваченных SQL-запросов и таблиц БД">
// Назначение: разбирает сырые SQL-запросы из SqlTraceCollector:
// 1) выделяет таблицы витрин/реестров и присоединённых справочников;
// 2) извлекает фильтры селекторов (metric_code, domain, flow_dir, source_system, record_type, company_id, даты);
// 3) безопасно подставляет параметры в SQL для визуального отображения;
// 4) после завершения трассировки выполняет read-only SELECT для определения фактического числа строк
//    (позволяет увидеть, какая ветка вернула данные, а какая оказалась пустой и ушла в fallback).
//</editor-fold>

/**
 * Анализатор структуры SQL-запросов, таблиц и селекторов витрин Puls.
 */
final class SqlQueryAnalyzer {

  /**
   * Таблицы справочников первой очереди 1С-импорта.
   *
   * @var array<int, string>
   */
  public const DICTIONARY_TABLES = [
    'puls_company',
    'puls_region',
    'puls_client',
    'puls_nomenclature',
    'puls_direction',
    'puls_warehouse',
    'puls_culture',
    'puls_currency',
    'puls_outcome_category',
    'puls_bdr_item',
    'puls_bdds_item',
  ];

  /**
   * Служебные таблицы портала, не являющиеся источниками аналитических данных.
   *
   * @var array<int, string>
   */
  private const IGNORED_TABLES = [
    'puls_user_company',
    'puls_user_widget',
    'puls_user_favorite',
    'puls_report_note',
    'puls_import_log',
  ];

  /**
   * Описания назначений основных таблиц Puls для понятного вывода администратору.
   *
   * @var array<string, string>
   */
  private const TABLE_LABELS = [
    'puls_kpi_metric' => 'Универсальная витрина KPI, бюджетов, долгов и ручных метрик',
    'puls_trade_production' => 'Витрина отгрузок, контрактов, планов и выпуска продукции',
    'puls_cash_flow' => 'Витрина прихода и расхода денежных средств (ДДС)',
    'puls_debt_realization' => 'Оперативный реестр дебиторской задолженности по договорам и УПД',
    'puls_bank_doc' => 'Реестр банковских выписок, кассы и депозитных остатков',
    'puls_remains' => 'Партионные складские остатки со сроками годности',
    'puls_analog_price' => 'Мониторинг закупочных цен производителей в КНР и логистики',
    'puls_currency_rate' => 'История курсов валют (1С и ЦБ РФ)',
    'puls_registration' => 'Реестр свидетельств государственной регистрации СЗР',
    'puls_registration_nom' => 'Связи регистраций СЗР с номенклатурой',
    'puls_registration_culture' => 'Связи регистраций СЗР с культурами',
    'puls_company' => 'Справочник предприятий и бизнес-контекстов холдинга',
    'puls_client' => 'Справочник контрагентов',
    'puls_nomenclature' => 'Справочник номенклатуры',
    'puls_direction' => 'Справочник направлений деятельности',
    'puls_warehouse' => 'Справочник складов',
    'puls_culture' => 'Справочник сельскохозяйственных культур',
    'puls_region' => 'Справочник регионов',
    'puls_currency' => 'Справочник валют',
    'puls_outcome_category' => 'Справочник статей расходов ДС',
    'puls_bdr_item' => 'Справочник статей БДР',
    'puls_bdds_item' => 'Справочник статей БДДС',
  ];

  private const MAX_ROWCOUNT_PROBES = 40;

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * Разбирает массив перехваченных SQL-запросов и сводит таблицы/селекторы.
   *
   * @param array<int, array<string, mixed>> $raw_entries
   *
   * @return array<string, mixed>
   */
  public function analyze(array $raw_entries): array {
    $queries = [];
    $fact_tables = [];
    $dictionary_tables = [];
    $all_selectors = [
      'metric_code' => [],
      'domain' => [],
      'flow_dir' => [],
      'source_system' => [],
      'record_type' => [],
      'company_ids' => [],
    ];
    $probes_count = 0;

    foreach ($raw_entries as $entry) {
      $sql = (string) ($entry['sql'] ?? '');
      $args = is_array($entry['args'] ?? NULL) ? $entry['args'] : [];
      $tables_info = $this->extractTables($sql);

      // Отбрасываем системные запросы (например, справочник компаний при резолвинге без аналитики).
      $relevant_tables = array_values(array_diff($tables_info['all'], self::IGNORED_TABLES));
      if ($relevant_tables === []) {
        continue;
      }

      $selectors = $this->extractSelectors($sql, $args);
      $row_count = NULL;
      if ($probes_count < self::MAX_ROWCOUNT_PROBES && $this->isSafeSelect($sql)) {
        $row_count = $this->probeRowCount($sql, $args);
        $probes_count++;
      }

      $interpolated = $this->interpolateSql($sql, $args);

      // Накапливаем сводку по таблицам.
      foreach ($relevant_tables as $tbl) {
        $is_dict = in_array($tbl, self::DICTIONARY_TABLES, TRUE);
        $target = &$fact_tables;
        if ($is_dict) {
          $target = &$dictionary_tables;
        }

        if (!isset($target[$tbl])) {
          $target[$tbl] = [
            'table' => $tbl,
            'label' => self::TABLE_LABELS[$tbl] ?? 'Таблица БД портала',
            'role' => $is_dict ? 'dictionary' : 'fact',
            'query_count' => 0,
            'total_rows' => 0,
            'has_non_empty_result' => FALSE,
            'selectors' => [
              'metric_code' => [],
              'domain' => [],
              'flow_dir' => [],
              'source_system' => [],
              'record_type' => [],
              'company_ids' => [],
            ],
          ];
        }

        $target[$tbl]['query_count']++;
        if ($row_count !== NULL) {
          $target[$tbl]['total_rows'] += $row_count;
          if ($row_count > 0) {
            $target[$tbl]['has_non_empty_result'] = TRUE;
          }
        }

        // К справочникам не привязываем метрики/домены основной витрины, чтобы не путать фильтры.
        if (!$is_dict || $tables_info['primary'] === [$tbl]) {
          foreach (['metric_code', 'domain', 'flow_dir', 'source_system', 'record_type', 'company_ids'] as $key) {
            foreach ($selectors[$key] as $val) {
              $target[$tbl]['selectors'][$key][$val] = $val;
            }
          }
        }
        unset($target);
      }

      foreach (['metric_code', 'domain', 'flow_dir', 'source_system', 'record_type', 'company_ids'] as $key) {
        foreach ($selectors[$key] as $val) {
          $all_selectors[$key][$val] = $val;
        }
      }

      $queries[] = [
        'sql' => $interpolated,
        'raw_sql' => $sql,
        'elapsed_ms' => (float) ($entry['elapsed_ms'] ?? 0.0),
        'row_count' => $row_count,
        'primary_tables' => $tables_info['primary'],
        'joined_tables' => $tables_info['joined'],
        'selectors' => $selectors,
        'stack' => $entry['stack'] ?? [],
      ];
    }

    $normalize_selectors = static function (array $map): array {
      foreach ($map as $k => $vals) {
        $map[$k] = array_values($vals);
      }
      return $map;
    };

    foreach ($fact_tables as &$item) {
      $item['selectors'] = $normalize_selectors($item['selectors']);
    }
    unset($item);
    foreach ($dictionary_tables as &$item) {
      $item['selectors'] = $normalize_selectors($item['selectors']);
    }
    unset($item);

    return [
      'queries' => $queries,
      'fact_tables' => array_values($fact_tables),
      'dictionary_tables' => array_values($dictionary_tables),
      'selectors' => $normalize_selectors($all_selectors),
    ];
  }

  /**
   * Извлекает имена таблиц puls_* из SQL с разделением на FROM и JOIN.
   *
   * @return array{primary: array<int, string>, joined: array<int, string>, all: array<int, string>}
   */
  private function extractTables(string $sql): array {
    $primary = [];
    $joined = [];

    if (preg_match_all('/\bFROM\s+[`"\[\{]*([a-z0-9_]*?(puls_[a-z0-9_]+))[`"\}\]]*/i', $sql, $m)) {
      foreach ($m[2] as $tbl) {
        $primary[$tbl] = $tbl;
      }
    }
    if (preg_match_all('/\bJOIN\s+[`"\[\{]*([a-z0-9_]*?(puls_[a-z0-9_]+))[`"\}\]]*/i', $sql, $m)) {
      foreach ($m[2] as $tbl) {
        if (!isset($primary[$tbl])) {
          $joined[$tbl] = $tbl;
        }
      }
    }

    $all = array_values(array_unique(array_merge(array_values($primary), array_values($joined))));
    return [
      'primary' => array_values($primary),
      'joined' => array_values($joined),
      'all' => $all,
    ];
  }

  /**
   * Извлекает значения ключевых фильтров (metric_code, domain, flow_dir, source_system, record_type, company_id).
   *
   * @param array<string, mixed> $args
   *
   * @return array<string, array<int, mixed>>
   */
  private function extractSelectors(string $sql, array $args): array {
    $result = [
      'metric_code' => [],
      'domain' => [],
      'flow_dir' => [],
      'source_system' => [],
      'record_type' => [],
      'company_ids' => [],
      'dates' => [],
    ];

    $string_fields = ['metric_code', 'domain', 'flow_dir', 'source_system', 'record_type'];
    foreach ($string_fields as $field) {
      $col_expr = '(?:[`"]?[a-z0-9_]+[`"]?\.)?[`"]?' . $field . '[`"]?';
      $pattern_eq = '/' . $col_expr . '\s*=\s*(:[a-z0-9_]+|\'[^\']*\')/i';
      if (preg_match_all($pattern_eq, $sql, $m)) {
        foreach ($m[1] as $token) {
          foreach ($this->resolveSqlTokenValues($token, $args) as $val) {
            if ($val !== '') {
              $result[$field][$val] = $val;
            }
          }
        }
      }

      $pattern_in = '/' . $col_expr . '\s+IN\s*\(([^)]+)\)/i';
      if (preg_match_all($pattern_in, $sql, $m)) {
        foreach ($m[1] as $list_expr) {
          foreach (explode(',', $list_expr) as $part) {
            foreach ($this->resolveSqlTokenValues(trim($part), $args) as $val) {
              if ($val !== '') {
                $result[$field][$val] = $val;
              }
            }
          }
        }
      }
    }

    // Отдельно извлекаем company_id (как целые ID компаний).
    $cid_expr = '(?:[`"]?[a-z0-9_]+[`"]?\.)?[`"]?company_id[`"]?';
    if (preg_match_all('/' . $cid_expr . '\s*=\s*(:[a-z0-9_]+|\d+)/i', $sql, $m)) {
      foreach ($m[1] as $token) {
        foreach ($this->resolveSqlTokenValues($token, $args) as $val) {
          if (is_numeric($val) && (int) $val > 0) {
            $cid = (int) $val;
            $result['company_ids'][$cid] = $cid;
          }
        }
      }
    }
    if (preg_match_all('/' . $cid_expr . '\s+IN\s*\(([^)]+)\)/i', $sql, $m)) {
      foreach ($m[1] as $list_expr) {
        foreach (explode(',', $list_expr) as $part) {
          foreach ($this->resolveSqlTokenValues(trim($part), $args) as $val) {
            if (is_numeric($val) && (int) $val > 0) {
              $cid = (int) $val;
              $result['company_ids'][$cid] = $cid;
            }
          }
        }
      }
    }

    // Извлекаем даты фильтрации периода (операторы сравнения и BETWEEN).
    $date_col = '(?:[`"]?[a-z0-9_]+[`"]?\.)?[`"]?(?:period_date|record_date|doc_date|rate_date)[`"]?';
    $date_pattern = '/' . $date_col . '\s*(?:=|>=|<=|>|<)\s*(:[a-z0-9_]+|\'[^\']+\')/i';
    if (preg_match_all($date_pattern, $sql, $m)) {
      foreach ($m[1] as $token) {
        foreach ($this->resolveSqlTokenValues($token, $args) as $val) {
          if (preg_match('/^\d{4}-\d{2}-\d{2}/', $val)) {
            $result['dates'][$val] = $val;
          }
        }
      }
    }

    $between_pattern = '/' . $date_col . '\s+BETWEEN\s+(:[a-z0-9_]+|\'[^\']+\')\s+AND\s+(:[a-z0-9_]+|\'[^\']+\')/i';
    if (preg_match_all($between_pattern, $sql, $m)) {
      foreach (array_merge($m[1], $m[2]) as $token) {
        foreach ($this->resolveSqlTokenValues($token, $args) as $val) {
          if (preg_match('/^\d{4}-\d{2}-\d{2}/', $val)) {
            $result['dates'][$val] = $val;
          }
        }
      }
    }

    foreach ($result as $k => $vals) {
      $result[$k] = array_values($vals);
    }
    return $result;
  }

  /**
   * Разворачивает токен SQL (литерал или :placeholder) в строковые значения.
   *
   * @param array<string, mixed> $args
   *
   * @return array<int, string>
   */
  private function resolveSqlTokenValues(string $token, array $args): array {
    $token = trim($token);
    if ($token === '') {
      return [];
    }

    if (str_starts_with($token, ':')) {
      if (array_key_exists($token, $args)) {
        $val = $args[$token];
        if (is_array($val)) {
          return array_map(static fn(mixed $v): string => (string) $v, $val);
        }
        return [(string) $val];
      }
      return [];
    }

    if (str_starts_with($token, "'") && str_ends_with($token, "'")) {
      return [substr($token, 1, -1)];
    }

    return [$token];
  }

  /**
   * Подставляет значения плейсхолдеров в SQL для человекочитаемого отображения.
   *
   * @param array<string, mixed> $args
   */
  private function interpolateSql(string $sql, array $args): string {
    $clean_sql = trim((string) preg_replace('/\s+/', ' ', $sql));
    if ($args === []) {
      return $clean_sql;
    }

    // Сортируем ключи по убыванию длины, чтобы :d не заменил часть :d_from.
    $named = [];
    $positional = [];
    foreach ($args as $key => $value) {
      if (is_string($key) && str_starts_with($key, ':')) {
        $named[$key] = $this->formatArgValue($value);
      }
      elseif (is_int($key)) {
        $positional[] = $this->formatArgValue($value);
      }
    }

    if ($named !== []) {
      uksort($named, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
      $clean_sql = strtr($clean_sql, $named);
    }

    if ($positional !== []) {
      foreach ($positional as $replacement) {
        $clean_sql = (string) preg_replace('/\?/', $replacement, $clean_sql, 1);
      }
    }

    return $clean_sql;
  }

  private function formatArgValue(mixed $value): string {
    if ($value === NULL) {
      return 'NULL';
    }
    if (is_bool($value)) {
      return $value ? '1' : '0';
    }
    if (is_int($value) || is_float($value)) {
      return (string) $value;
    }
    if (is_array($value)) {
      return implode(', ', array_map(fn(mixed $v): string => $this->formatArgValue($v), $value));
    }
    return "'" . str_replace("'", "''", (string) $value) . "'";
  }

  /**
   * Проверяет, что запрос является безопасным read-only SELECT без побочных эффектов.
   */
  private function isSafeSelect(string $sql): bool {
    if (!preg_match('/^\s*(?:SELECT|WITH)\b/i', $sql)) {
      return FALSE;
    }
    if (preg_match('/\b(?:INTO\s+OUTFILE|INTO\s+DUMPFILE|FOR\s+UPDATE|LOCK\s+IN\s+SHARE)\b/i', $sql)) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Выполняет SELECT повторно после остановки трассировки, чтобы узнать число строк.
   *
   * @param array<string, mixed> $args
   */
  private function probeRowCount(string $sql, array $args): ?int {
    try {
      $rows = $this->database->query($sql, $args)->fetchAll();
      return count($rows);
    }
    catch (\Throwable) {
      return NULL;
    }
  }

}
