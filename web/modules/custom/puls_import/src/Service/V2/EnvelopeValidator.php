<?php

declare(strict_types=1);

namespace Drupal\puls_import\Service\V2;

use Drupal\puls_import\Service\ImportDataHelper;

//<editor-fold defaultstate="collapsed" desc="Описание: валидатор конверта и строк HTTP Push API v2">
// Назначение: проверяет структуру JSON-конверта v2 (schema_version, stream, batch_id, generated_at,
// source, scope, controls.row_count, controls.sha256) и построчно валидирует массив rows
// согласно row_schema потока, отделяя корректные строки от брака для таблицы карантина.
//</editor-fold>

/**
 * Валидатор входящих пакетов HTTP Push API v2.
 */
final class EnvelopeValidator {

  private const ALLOWED_SYSTEMS = ['erp', 'buh', 'zup', 'manual'];

  public function __construct(
    private readonly ImportDataHelper $helper,
  ) {}

  /**
   * Проверяет конверт и фильтрует строки в valid_rows и quarantine_rows.
   *
   * @param array<string, mixed> $stream
   * @param array<string, mixed> $envelope
   *
   * @return array{
   *   valid: bool,
   *   fatal_errors: array<int, string>,
   *   warnings: array<int, string>,
   *   generated_at: int,
   *   content_hash: string,
   *   valid_rows: array<int, array<string, mixed>>,
   *   quarantine_rows: array<int, array{row_index: int, reason_code: string, reason_message: string, row_json: string}>
   * }
   */
  public function validate(string $expectedStreamId, array $stream, array $envelope): array {
    $errors = [];
    $warnings = [];

    if ((string) ($envelope['schema_version'] ?? '') !== '2.0') {
      $errors[] = 'Поле schema_version должно быть равно "2.0".';
    }

    $streamInBody = (string) ($envelope['stream'] ?? '');
    if ($streamInBody !== $expectedStreamId) {
      $errors[] = sprintf('Поле stream ("%s") не совпадает с потоком URL ("%s").', $streamInBody, $expectedStreamId);
    }

    $batchId = trim((string) ($envelope['batch_id'] ?? ''));
    if ($batchId === '' || mb_strlen($batchId) > 64) {
      $errors[] = 'Поле batch_id обязательно и не должно превышать 64 символа.';
    }

    $generatedAt = $this->helper->parseDateTimeTs($envelope['generated_at'] ?? NULL);
    if ($generatedAt <= 0) {
      $errors[] = 'Поле generated_at должно быть корректной датой ISO-8601 или Unix timestamp.';
    }

    $source = $envelope['source'] ?? NULL;
    if (!is_array($source)) {
      $errors[] = 'Объект source обязателен.';
      $source = [];
    }
    else {
      $sys = strtolower(trim((string) ($source['system'] ?? '')));
      if (!in_array($sys, self::ALLOWED_SYSTEMS, TRUE)) {
        $errors[] = sprintf('Поле source.system ("%s") должно быть одним из: %s.', $sys, implode(', ', self::ALLOWED_SYSTEMS));
      }
      $inn = trim((string) ($source['inn'] ?? ''));
      $compName = trim((string) ($source['company_name'] ?? ''));
      if (!empty($stream['requires_company']) && $inn === '') {
        $errors[] = 'Для этого потока обязательно поле source.inn.';
      }
      elseif ($expectedStreamId === 'bank_docs' && $inn === '' && $compName === '') {
        $errors[] = 'Для bank_docs укажите source.inn или source.company_name.';
      }
    }

    $scope = $envelope['scope'] ?? NULL;
    if (!is_array($scope)) {
      $errors[] = 'Объект scope обязателен.';
      $scope = [];
    }
    else {
      $mode = trim((string) ($scope['mode'] ?? ''));
      if (!in_array($mode, $stream['allowed_modes'], TRUE)) {
        $errors[] = sprintf('Режим scope.mode ("%s") недопустим для %s. Разрешены: %s.', $mode, $expectedStreamId, implode(', ', $stream['allowed_modes']));
      }
      if ($expectedStreamId === 'cash_flow') {
        $dir = strtolower(trim((string) ($scope['flow_dir'] ?? '')));
        if (!in_array($dir, ['in', 'out'], TRUE)) {
          $errors[] = 'Для cash_flow обязательно поле scope.flow_dir ("in" или "out").';
        }
      }
      if ($expectedStreamId === 'production') {
        $gran = strtolower(trim((string) ($scope['granularity'] ?? '')));
        if (!in_array($gran, ['company', 'client', 'direction', 'nomenclature'], TRUE)) {
          $errors[] = 'Для production обязательно поле scope.granularity (company|client|direction|nomenclature).';
        }
      }
    }

    $rows = $envelope['rows'] ?? NULL;
    if (!is_array($rows)) {
      $errors[] = 'Поле rows должно быть массивом объектов.';
      $rows = [];
    }

    // Сверка controls.row_count и controls.sha256.
    $canonicalRowsJson = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
    $controlsPayload = [
      'rows' => $rows,
      'deactivate_ids' => $envelope['deactivate_ids'] ?? [],
      'balances' => $envelope['balances'] ?? [],
      'currencies' => $envelope['currencies'] ?? [],
      'delete_doc_ids' => $envelope['delete_doc_ids'] ?? [],
    ];
    $contentHash = hash('sha256', json_encode($controlsPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $canonicalRowsJson);

    if (isset($envelope['controls']) && is_array($envelope['controls'])) {
      $controls = $envelope['controls'];
      if (isset($controls['row_count']) && (int) $controls['row_count'] !== count($rows)) {
        $errors[] = sprintf('Контрольное число строк controls.row_count (%d) не совпадает с фактическим (%d).', (int) $controls['row_count'], count($rows));
      }
      if (!empty($controls['sha256'])) {
        $declaredHash = strtolower(trim((string) $controls['sha256']));
        $rowsOnlyHash = hash('sha256', $canonicalRowsJson);
        if (!hash_equals($rowsOnlyHash, $declaredHash) && !hash_equals($contentHash, $declaredHash)) {
          $errors[] = 'Контрольная сумма controls.sha256 не совпадает с содержимым пакета.';
        }
      }
    }

    if ($errors !== []) {
      return [
        'valid' => FALSE,
        'fatal_errors' => $errors,
        'warnings' => $warnings,
        'generated_at' => $generatedAt,
        'content_hash' => $contentHash,
        'valid_rows' => [],
        'quarantine_rows' => [],
      ];
    }

    // Построчная валидация по row_schema.
    $rowSchema = $stream['row_schema'] ?? [];
    $validRows = [];
    $quarantineRows = [];

    foreach ($rows as $idx => $row) {
      if (!is_array($row)) {
        $quarantineRows[] = $this->makeQuarantineItem((int) $idx, 'invalid_row_type', 'Строка должна быть JSON-объектом.', $row);
        continue;
      }

      $rowIssue = $this->validateSingleRow($expectedStreamId, $rowSchema, $row, $scope);
      if ($rowIssue !== NULL) {
        $quarantineRows[] = $this->makeQuarantineItem((int) $idx, $rowIssue['code'], $rowIssue['message'], $row);
        continue;
      }

      $validRows[] = $row;
    }

    // Если браковано более 50% строк при существенном объёме (>= 5) — отклоняем весь пакет (422).
    if (count($rows) >= 5 && count($quarantineRows) > count($rows) * 0.5) {
      $errors[] = sprintf('Доля бракованных строк превысила 50%% (%d из %d). Пакет отклонён целиком.', count($quarantineRows), count($rows));
    }
    elseif ($quarantineRows !== []) {
      $warnings[] = sprintf('В карантин отправлено строк: %d из %d.', count($quarantineRows), count($rows));
    }

    return [
      'valid' => $errors === [],
      'fatal_errors' => $errors,
      'warnings' => $warnings,
      'generated_at' => $generatedAt,
      'content_hash' => $contentHash,
      'valid_rows' => $validRows,
      'quarantine_rows' => $quarantineRows,
    ];
  }

  /**
   * Проверяет одну строку согласно схеме потока.
   *
   * @param array<string, array<string, mixed>> $rowSchema
   * @param array<string, mixed> $row
   * @param array<string, mixed> $scope
   *
   * @return array{code: string, message: string}|null
   */
  private function validateSingleRow(string $streamId, array $rowSchema, array $row, array $scope): ?array {
    foreach ($rowSchema as $field => $rule) {
      $val = $row[$field] ?? NULL;
      $isEmpty = $val === NULL || $val === '' || $val === [];

      if (!empty($rule['required']) && $isEmpty) {
        return [
          'code' => 'missing_required_field',
          'message' => sprintf('Отсутствует обязательное поле "%s".', $field),
        ];
      }

      if ($isEmpty) {
        continue;
      }

      if (is_string($val) && str_contains($val, '<Объект не найден>')) {
        return [
          'code' => 'broken_1c_ref',
          'message' => sprintf('Битая ссылка 1С "<Объект не найден>" в поле "%s".', $field),
        ];
      }

      if ($rule['type'] === 'date' || $rule['type'] === 'datetime') {
        $parsed = $this->helper->parseDate($val);
        if ($parsed === NULL) {
          return [
            'code' => 'invalid_date',
            'message' => sprintf('Некорректная дата в поле "%s": "%s".', $field, (string) $val),
          ];
        }
      }
      elseif ($rule['type'] === 'number') {
        if (!is_int($val) && !is_float($val)) {
          $clean = str_replace(["\u{00A0}", "\u{202F}", ' ', ','], ['', '', '', '.'], trim((string) $val));
          if (!is_numeric($clean)) {
            return [
              'code' => 'invalid_number',
              'message' => sprintf('Нечисловое значение в поле "%s": "%s".', $field, (string) $val),
            ];
          }
        }
      }
      elseif ($rule['type'] === 'enum') {
        $allowed = array_map('strval', $rule['values'] ?? []);
        if (!in_array(strtolower(trim((string) $val)), $allowed, TRUE)) {
          return [
            'code' => 'invalid_enum',
            'message' => sprintf('Недопустимое значение "%s" в поле "%s" (ожидалось: %s).', (string) $val, $field, implode('|', $allowed)),
          ];
        }
      }
      elseif ($rule['type'] === 'string_array' && !is_array($val)) {
        return [
          'code' => 'invalid_array',
          'message' => sprintf('Поле "%s" должно быть массивом строк.', $field),
        ];
      }
    }

    // Специфические межполевые проверки.
    if ($streamId === 'kpi_metrics') {
      $metricCode = trim((string) ($row['metric_code'] ?? ($scope['metric_code'] ?? '')));
      if ($metricCode === '') {
        return [
          'code' => 'missing_metric_code',
          'message' => 'Для kpi_metrics необходимо указать metric_code в строке или в scope.metric_code.',
        ];
      }
    }

    if ($streamId === 'remains') {
      if (trim((string) ($row['nom_id'] ?? '')) === '' && trim((string) ($row['artikul'] ?? '')) === '') {
        return [
          'code' => 'missing_nomenclature_key',
          'message' => 'Для строки остатков укажите nom_id или artikul.',
        ];
      }
    }

    return NULL;
  }

  /**
   * Формирует запись для таблицы карантина.
   *
   * @return array{row_index: int, reason_code: string, reason_message: string, row_json: string}
   */
  private function makeQuarantineItem(int $index, string $code, string $message, mixed $row): array {
    $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    if (mb_strlen($json) > 16000) {
      $json = mb_substr($json, 0, 16000) . '...';
    }
    return [
      'row_index' => $index,
      'reason_code' => mb_substr($code, 0, 64),
      'reason_message' => mb_substr($message, 0, 512),
      'row_json' => $json,
    ];
  }

}
