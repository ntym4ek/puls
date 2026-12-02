<?php

declare(strict_types=1);

namespace Drupal\puls_widgets\Manual;

use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Универсальный сервис табличного ручного ввода метрик (поддержка вставки из Excel).
 */
final class ManualMetricGridService {

  /**
   * Разрешённые типы строк произвольной финансовой матрицы.
   *
   * @var array<int, string>
   */
  private const SHEET_ROW_STYLES = [
    'normal',
    'bold',
    'section',
    'percent',
    'total_span',
    'divider',
  ];

  private const MAX_SHEET_COLS = 30;
  private const MAX_SHEET_ROWS = 150;

  public function __construct(
    private readonly Connection $database,
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Проверяет, зарегистрирована ли схема ручного ввода для виджета и контекста.
   */
  public function hasSchema(string $widget_id, int $company_id, int $year, int $month): bool {
    return $this->getGridSchema($widget_id, $company_id, $year, $month) !== NULL;
  }

  /**
   * Возвращает схему таблицы ручного ввода с текущими значениями из БД.
   *
   * Отраслевые модули (puls_operations, puls_finance и др.) регистрируют схемы
   * через hook_puls_manual_schemas_alter(array &$schemas, array $context).
   */
  public function getGridSchema(string $widget_id, int $company_id, int $year, int $month): ?array {
    $schemas = [];
    $context = [
      'widget_id' => $widget_id,
      'company_id' => $company_id,
      'year' => $year,
      'month' => $month,
    ];
    $this->moduleHandler->alter('puls_manual_schemas', $schemas, $context);

    if (!isset($schemas[$widget_id]) || !is_array($schemas[$widget_id])) {
      return NULL;
    }

    $schema = $schemas[$widget_id];
    $schema['widget_id'] = $widget_id;
    $schema['company_id'] = $company_id;
    $schema['year'] = $year;
    $schema['month'] = $month;
    $schema += [
      'instructions' => 'Скопируйте диапазон чисел в Excel (Ctrl+C) и вставьте (Ctrl+V) в любую редактируемую ячейку таблицы.',
      'unit_label' => '₽',
      'columns' => [],
      'rows' => [],
    ];

    return $schema;
  }

  /**
   * Сохраняет изменённые ячейки таблицы ручного ввода в puls_kpi_metric.
   *
   * @param array<int, array{row_key: string, col_key: string, value: mixed}> $cells
   *
   * @return array{updated: int, deleted: int}
   */
  public function saveGrid(
    string $widget_id,
    int $company_id,
    int $year,
    int $month,
    array $cells,
  ): array {
    $schema = $this->getGridSchema($widget_id, $company_id, $year, $month);
    if ($schema === NULL) {
      throw new \InvalidArgumentException('Схема ручного ввода не найдена для виджета ' . $widget_id);
    }

    $columns_by_key = [];
    foreach ($schema['columns'] as $col) {
      $columns_by_key[(string) $col['key']] = $col;
    }

    $rows_by_key = [];
    foreach ($schema['rows'] as $row) {
      $rows_by_key[(string) $row['row_key']] = $row;
    }

    $scale = (float) ($schema['scale_factor'] ?? 1.0);
    $updated = 0;
    $deleted = 0;
    $now = time();

    $transaction = $this->database->startTransaction();
    try {
      foreach ($cells as $cell) {
        if (!is_array($cell)) {
          continue;
        }
        $row_key = (string) ($cell['row_key'] ?? '');
        $col_key = (string) ($cell['col_key'] ?? '');
        if (!isset($rows_by_key[$row_key], $columns_by_key[$col_key])) {
          continue;
        }

        $col = $columns_by_key[$col_key];
        if (empty($col['editable'])) {
          continue;
        }

        $row = $rows_by_key[$row_key];
        $target = $row['targets'][$col_key] ?? ($col['target'] ?? []);
        if (!is_array($target)) {
          $target = [];
        }

        $raw_value = $cell['value'] ?? NULL;
        $parsed = $this->parseNumericValue($raw_value);
        $metric_code = (string) ($target['metric_code'] ?? $row['metric_code'] ?? '');
        $source_system = (string) ($target['source_system'] ?? $row['source_system'] ?? 'manual');
        $record_type = (string) ($target['record_type'] ?? $col['record_type'] ?? 'plan');
        $period_date = (string) ($target['period_date'] ?? $row['period_date'] ?? '');
        $dimension_type = (string) ($target['dimension_type'] ?? $row['dimension_type'] ?? 'none');
        $dimension_id = (int) ($target['dimension_id'] ?? $row['dimension_id'] ?? 0);
        $sub_key = (string) ($target['sub_key'] ?? $row['sub_key'] ?? '');
        $target_field = (string) ($target['field'] ?? $col['target_field'] ?? (($col['type'] ?? 'money') === 'units' ? 'value_units' : 'value_money'));

        if ($metric_code === '' || $period_date === '') {
          continue;
        }

        $existing_id = $this->database->select('puls_kpi_metric', 'm')
          ->fields('m', ['id'])
          ->condition('metric_code', $metric_code)
          ->condition('company_id', $company_id)
          ->condition('source_system', $source_system)
          ->condition('record_type', $record_type)
          ->condition('period_date', $period_date)
          ->condition('dimension_type', $dimension_type)
          ->condition('dimension_id', $dimension_id)
          ->condition('sub_key', $sub_key)
          ->range(0, 1)
          ->execute()
          ->fetchField();

        if ($parsed === NULL) {
          if ($existing_id && in_array($target_field, ['value_money', 'value_money_extra', 'value_units'], TRUE)) {
            $this->database->update('puls_kpi_metric')
              ->fields([$target_field => 0.0, 'updated_at' => $now])
              ->condition('id', (int) $existing_id)
              ->execute();

            // Удаляем строку только если все числовые поля и payload пусты (иначе затрём соседний срез).
            $current = $this->database->select('puls_kpi_metric', 'm')
              ->fields('m', ['value_money', 'value_money_extra', 'value_units', 'payload'])
              ->condition('id', (int) $existing_id)
              ->execute()
              ->fetchObject();

            if (
              $current
              && abs((float) $current->value_money) < 0.0001
              && abs((float) $current->value_money_extra) < 0.0001
              && abs((float) $current->value_units) < 0.0001
              && ($current->payload === NULL || $current->payload === '')
            ) {
              $this->database->delete('puls_kpi_metric')
                ->condition('id', (int) $existing_id)
                ->execute();
              $deleted++;
            }
            else {
              $updated++;
            }
          }
          continue;
        }

        $db_value = round($parsed * $scale, 2);
        if ($existing_id) {
          $this->database->update('puls_kpi_metric')
            ->fields([
              $target_field => $db_value,
              'updated_at' => $now,
            ])
            ->condition('id', (int) $existing_id)
            ->execute();
        }
        else {
          $fields = [
            'metric_code' => $metric_code,
            'company_id' => $company_id,
            'source_system' => $source_system,
            'record_type' => $record_type,
            'period_date' => $period_date,
            'dimension_type' => $dimension_type,
            'dimension_id' => $dimension_id,
            'sub_key' => $sub_key,
            'value_money' => $target_field === 'value_money' ? $db_value : 0.0,
            'value_money_extra' => $target_field === 'value_money_extra' ? $db_value : 0.0,
            'value_units' => $target_field === 'value_units' ? $db_value : 0.0,
            'updated_at' => $now,
          ];
          $this->database->insert('puls_kpi_metric')->fields($fields)->execute();
        }
        $updated++;
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }

    return [
      'updated' => $updated,
      'deleted' => $deleted,
    ];
  }

  /**
   * Парсит число из ввода пользователя или буфера обмена Excel («1 250 000,50» -> 1250000.5).
   */
  public function parseNumericValue(mixed $raw): ?float {
    if ($raw === NULL || $raw === '') {
      return NULL;
    }
    if (is_int($raw) || is_float($raw)) {
      return (float) $raw;
    }

    $str = (string) $raw;
    // Удаляем обычные, неразрывные и узкие пробелы, а также знак валюты.
    $str = preg_replace('/[\s\x{00A0}\x{202F}₽]+/u', '', trim($str)) ?? '';
    if ($str === '' || $str === '-' || $str === '—') {
      return NULL;
    }
    // Заменяем типографский минус и русскую десятичную запятую.
    $str = str_replace(['−', '–', ','], ['-', '-', '.'], $str);
    // Если точек больше одной (разделители тысяч 1.250.000), оставляем только последнюю как десятичную.
    if (substr_count($str, '.') > 1) {
      $parts = explode('.', $str);
      $last = array_pop($parts);
      $str = implode('', $parts) . '.' . $last;
    }

    return is_numeric($str) ? (float) $str : NULL;
  }

  /**
   * Загружает сохранённую произвольную матрицу из puls_kpi_metric.payload.
   *
   * @return array{corner: string, headers: array<int, string>, rows: array<int, array<string, mixed>>}|null
   */
  public function loadSheet(string $metric_code, int $company_id, string $period_date, string $record_type): ?array {
    $payload = $this->database->select('puls_kpi_metric', 'm')
      ->fields('m', ['payload'])
      ->condition('metric_code', $metric_code)
      ->condition('company_id', $company_id)
      ->condition('period_date', $period_date)
      ->condition('record_type', $record_type)
      ->condition('dimension_type', 'sheet')
      ->condition('dimension_id', 0)
      ->condition('sub_key', '')
      ->range(0, 1)
      ->execute()
      ->fetchField();

    if (!is_string($payload) || $payload === '') {
      return NULL;
    }

    $decoded = json_decode($payload, TRUE);
    if (!is_array($decoded)) {
      return NULL;
    }

    return $this->normalizeSheetPayload($decoded);
  }

  /**
   * Возвращает структуру последнего заполненного периода (< $period_date) с пустыми ячейками.
   *
   * @return array<string, mixed>|null
   */
  public function loadPreviousSheetTemplate(
    string $metric_code,
    int $company_id,
    string $period_date,
    string $record_type,
  ): ?array {
    // Сначала ищем предыдущий период с тем же типом (месяц / нарастающий), затем — любой тип.
    $row = $this->database->select('puls_kpi_metric', 'm')
      ->fields('m', ['period_date', 'payload'])
      ->condition('metric_code', $metric_code)
      ->condition('company_id', $company_id)
      ->condition('period_date', $period_date, '<')
      ->condition('record_type', $record_type)
      ->condition('dimension_type', 'sheet')
      ->orderBy('period_date', 'DESC')
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchObject();

    if (!$row) {
      $row = $this->database->select('puls_kpi_metric', 'm')
        ->fields('m', ['period_date', 'payload'])
        ->condition('metric_code', $metric_code)
        ->condition('company_id', $company_id)
        ->condition('period_date', $period_date, '<')
        ->condition('dimension_type', 'sheet')
        ->orderBy('period_date', 'DESC')
        ->orderBy('id', 'DESC')
        ->range(0, 1)
        ->execute()
        ->fetchObject();
    }

    if (!$row || !is_string($row->payload) || $row->payload === '') {
      return NULL;
    }

    $decoded = json_decode($row->payload, TRUE);
    $sheet = is_array($decoded) ? $this->normalizeSheetPayload($decoded) : NULL;
    if ($sheet === NULL) {
      return NULL;
    }

    $col_count = count($sheet['headers']);
    $template_rows = [];
    foreach ($sheet['rows'] as $r) {
      $style = (string) $r['style'];
      $entry = [
        'label' => (string) $r['label'],
        'style' => $style,
        'cells' => in_array($style, ['section', 'divider', 'total_span'], TRUE) ? [] : array_fill(0, $col_count, ''),
      ];
      if ($style === 'total_span') {
        $entry['span_value'] = '';
      }
      $template_rows[] = $entry;
    }

    return [
      'period_date' => (string) $row->period_date,
      'corner' => '',
      'headers' => $sheet['headers'],
      'rows' => $template_rows,
    ];
  }

  /**
   * Проверяет, использовала ли компания режим произвольной матрицы ранее.
   */
  public function hasAnySheetForCompany(string $metric_code, int $company_id): bool {
    $id = $this->database->select('puls_kpi_metric', 'm')
      ->fields('m', ['id'])
      ->condition('metric_code', $metric_code)
      ->condition('company_id', $company_id)
      ->condition('dimension_type', 'sheet')
      ->range(0, 1)
      ->execute()
      ->fetchField();

    return (bool) $id;
  }

  /**
   * Валидирует и нормализует структуру произвольной таблицы.
   *
   * @return array{corner: string, headers: array<int, string>, rows: array<int, array<string, mixed>>}|null
   */
  public function normalizeSheetPayload(mixed $raw): ?array {
    if (!is_array($raw)) {
      return NULL;
    }

    $raw_headers = $raw['headers'] ?? NULL;
    $raw_rows = $raw['rows'] ?? NULL;
    if (!is_array($raw_headers) || !is_array($raw_rows)) {
      return NULL;
    }

    $headers = [];
    foreach (array_slice($raw_headers, 0, self::MAX_SHEET_COLS) as $idx => $h) {
      $clean = $this->cleanSheetString($h, 160);
      $headers[] = $clean !== '' ? $clean : ('Колонка ' . ($idx + 1));
    }

    $col_count = count($headers);
    if ($col_count === 0) {
      return NULL;
    }

    $rows = [];
    foreach (array_slice($raw_rows, 0, self::MAX_SHEET_ROWS) as $r) {
      if (!is_array($r)) {
        continue;
      }

      $style = (string) ($r['style'] ?? 'normal');
      if (!in_array($style, self::SHEET_ROW_STYLES, TRUE)) {
        $style = 'normal';
      }

      $label = $this->cleanSheetString($r['label'] ?? '', 255);
      if ($style === 'divider') {
        $rows[] = [
          'label' => '',
          'style' => 'divider',
          'cells' => [],
        ];
        continue;
      }

      if ($style === 'section') {
        $rows[] = [
          'label' => $label,
          'style' => 'section',
          'cells' => [],
        ];
        continue;
      }

      if ($style === 'total_span') {
        $rows[] = [
          'label' => $label,
          'style' => 'total_span',
          'span_value' => $this->cleanSheetString($r['span_value'] ?? '', 64),
          'cells' => [],
        ];
        continue;
      }

      $raw_cells = is_array($r['cells'] ?? NULL) ? array_values($r['cells']) : [];
      $cells = [];
      for ($i = 0; $i < $col_count; $i++) {
        $cells[] = $this->cleanSheetString($raw_cells[$i] ?? '', 64);
      }

      $rows[] = [
        'label' => $label,
        'style' => $style,
        'cells' => $cells,
      ];
    }

    if ($rows === []) {
      return NULL;
    }

    return [
      'corner' => $this->cleanSheetString($raw['corner'] ?? '', 128),
      'headers' => $headers,
      'rows' => $rows,
    ];
  }

  /**
   * Сохраняет или удаляет произвольную матрицу БДР в puls_kpi_metric.
   *
   * @return array{updated: int, deleted: int}
   */
  public function saveSheet(
    string $widget_id,
    int $company_id,
    int $year,
    int $month,
    mixed $raw_sheet,
  ): array {
    $schema = $this->getGridSchema($widget_id, $company_id, $year, $month);
    if ($schema === NULL || empty($schema['supports_sheet']) || empty($schema['sheet_config'])) {
      throw new \InvalidArgumentException('Виджет не поддерживает сохранение произвольной таблицы: ' . $widget_id);
    }

    $cfg = $schema['sheet_config'];
    $metric_code = (string) ($cfg['metric_code'] ?? '');
    $record_type = (string) ($cfg['record_type'] ?? '');
    $period_date = (string) ($cfg['period_date'] ?? '');

    if ($metric_code === '' || $record_type === '' || $period_date === '') {
      throw new \InvalidArgumentException('Некорректная конфигурация произвольной таблицы для ' . $widget_id);
    }

    $clean = $this->normalizeSheetPayload($raw_sheet);
    if ($clean === NULL) {
      $deleted = $this->deleteSheet($metric_code, $company_id, $period_date, $record_type);
      return ['updated' => 0, 'deleted' => $deleted];
    }

    $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $now = time();

    $existing_id = $this->database->select('puls_kpi_metric', 'm')
      ->fields('m', ['id'])
      ->condition('metric_code', $metric_code)
      ->condition('company_id', $company_id)
      ->condition('source_system', 'manual')
      ->condition('record_type', $record_type)
      ->condition('period_date', $period_date)
      ->condition('dimension_type', 'sheet')
      ->condition('dimension_id', 0)
      ->condition('sub_key', '')
      ->range(0, 1)
      ->execute()
      ->fetchField();

    if ($existing_id) {
      $this->database->update('puls_kpi_metric')
        ->fields([
          'value_money' => 0.0,
          'value_money_extra' => 0.0,
          'value_units' => 0.0,
          'payload' => $json,
          'updated_at' => $now,
        ])
        ->condition('id', (int) $existing_id)
        ->execute();
    }
    else {
      $this->database->insert('puls_kpi_metric')
        ->fields([
          'metric_code' => $metric_code,
          'company_id' => $company_id,
          'source_system' => 'manual',
          'record_type' => $record_type,
          'period_date' => $period_date,
          'dimension_type' => 'sheet',
          'dimension_id' => 0,
          'sub_key' => '',
          'value_money' => 0.0,
          'value_money_extra' => 0.0,
          'value_units' => 0.0,
          'payload' => $json,
          'updated_at' => $now,
        ])
        ->execute();
    }

    return [
      'updated' => count($clean['rows']),
      'deleted' => 0,
    ];
  }

  /**
   * Удаляет произвольную матрицу за указанный период и срез.
   */
  public function deleteSheet(string $metric_code, int $company_id, string $period_date, string $record_type): int {
    return (int) $this->database->delete('puls_kpi_metric')
      ->condition('metric_code', $metric_code)
      ->condition('company_id', $company_id)
      ->condition('source_system', 'manual')
      ->condition('record_type', $record_type)
      ->condition('period_date', $period_date)
      ->condition('dimension_type', 'sheet')
      ->condition('dimension_id', 0)
      ->condition('sub_key', '')
      ->execute();
  }

  /**
   * Очищает строковое значение ячейки или заголовка и ограничивает длину.
   */
  private function cleanSheetString(mixed $raw, int $max_len): string {
    if ($raw === NULL || is_array($raw) || is_object($raw)) {
      return '';
    }
    $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', (string) $raw) ?? '';
    $str = preg_replace('/\s+/u', ' ', trim($str)) ?? trim($str);
    return mb_substr($str, 0, $max_len);
  }

}
