<?php

declare(strict_types=1);

namespace Drupal\puls_import\Service\V2;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\puls_import\Service\ImportDataHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

//<editor-fold defaultstate="collapsed" desc="Описание: оркестратор приёма пакетов HTTP Push API v2">
// Назначение: единая точка приёма стандартизированных пакетов v2 из 1С (и ручной загрузки).
// Реализует полный промышленный цикл:
// 1) валидацию схемы и строк (EnvelopeValidator) с отсевом брака в карантин;
// 2) построение изолированного scope_key (исторические периоды имеют собственный ключ и не блокируются);
// 3) проверку идемпотентности по batch_id и content_hash (unchanged без DELETE+INSERT);
// 4) защиту от опоздавших выгрузок (stale_rejected 409) по generated_at в рамках того же scope_key;
// 5) контроль суммы controls.sum_amount, Data Diff (before -> after) и Anomaly Check;
// 6) режим dry_run без записи в БД, транзакционную запись, Self-Healing missing_refs и сброс кэш-тегов.
//</editor-fold>

/**
 * Оркестратор приёма, проверки и транзакционного сохранения пакетов API v2.
 */
final class IngestV2Service {

  private const SUM_TOLERANCE = 0.01;

  public function __construct(
    private readonly Connection $database,
    private readonly CanonicalStreamRegistry $registry,
    private readonly EnvelopeValidator $validator,
    private readonly CanonicalWriteHandler $writer,
    private readonly ImportDataHelper $dataHelper,
    #[Autowire(service: 'lock')]
    private readonly LockBackendInterface $lock,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * Обрабатывает входящий конверт v2 для указанного потока.
   *
   * @param array<string, mixed> $envelope
   * @param array{dry_run?: bool, force?: bool, allow_stale?: bool} $options
   *
   * @return array<string, mixed>
   */
  public function ingest(string $streamId, array $envelope, array $options = []): array {
    $t0 = microtime(TRUE);
    $dryRun = !empty($options['dry_run']);
    $force = !empty($options['force']);
    $allowStale = !empty($options['allow_stale']);

    $stream = $this->registry->getStream($streamId);
    if ($stream === NULL) {
      return [
        'http_status' => 404,
        'status' => 'error',
        'stream' => $streamId,
        'message' => sprintf('Канонический поток v2 "%s" не зарегистрирован.', $streamId),
        'errors' => ['Неизвестный поток: ' . $streamId],
      ];
    }

    $validation = $this->validator->validate($streamId, $stream, $envelope);
    if (!$validation['valid']) {
      return [
        'http_status' => 422,
        'status' => 'validation_failed',
        'stream' => $streamId,
        'batch_id' => (string) ($envelope['batch_id'] ?? ''),
        'message' => 'Пакет не прошёл проверку контракта v2.',
        'errors' => $validation['fatal_errors'],
      ];
    }

    $batchId = trim((string) $envelope['batch_id']);
    $generatedAt = (int) $validation['generated_at'];
    $contentHash = (string) $validation['content_hash'];
    $validRows = $validation['valid_rows'];
    $quarantineRows = $validation['quarantine_rows'];
    $warnings = $validation['warnings'];

    $company = $this->resolveEnvelopeCompany($envelope);
    if (!empty($stream['requires_company']) && $company === NULL) {
      return [
        'http_status' => 422,
        'status' => 'validation_failed',
        'stream' => $streamId,
        'batch_id' => $batchId,
        'message' => sprintf('Организация с ИНН "%s" не найдена в справочнике puls_company.', (string) ($envelope['source']['inn'] ?? '')),
        'errors' => ['Организация не найдена в puls_company.'],
      ];
    }

    $scopeKey = $this->buildScopeKey($streamId, $stream, $envelope, $company);

    // 1. Проверка повторного batch_id (идемпотентность при ретраях 1С).
    if (!$dryRun && !$force) {
      $existingBatch = $this->database->select('puls_import_log', 'l')
        ->fields('l', ['id', 'status', 'records_processed', 'quarantined_count', 'created_at'])
        ->condition('batch_id', $batchId)
        ->condition('protocol_version', 'v2')
        ->condition('status', ['success', 'unchanged'], 'IN')
        ->range(0, 1)
        ->execute()
        ->fetchObject();
      if ($existingBatch) {
        return [
          'http_status' => 200,
          'status' => 'duplicate_batch',
          'stream' => $streamId,
          'batch_id' => $batchId,
          'scope_key' => $scopeKey,
          'records_processed' => (int) $existingBatch->records_processed,
          'quarantined_count' => (int) $existingBatch->quarantined_count,
          'message' => sprintf('Пакет %s уже был принят ранее (запись журнала #%d).', $batchId, (int) $existingBatch->id),
        ];
      }
    }

    // 2. Проверка состояния среза (защита от опоздавших пакетов + хэш без изменений).
    $scopeState = $this->database->select('puls_import_scope_state', 's')
      ->fields('s')
      ->condition('scope_key', $scopeKey)
      ->range(0, 1)
      ->execute()
      ->fetchObject();

    if ($scopeState && !$allowStale && (int) $scopeState->last_generated_at > 0 && $generatedAt < (int) $scopeState->last_generated_at) {
      $msg = sprintf(
        'Пакет отклонён как устаревший для среза %s: generated_at=%s < last_generated_at=%s.',
        $scopeKey,
        gmdate('Y-m-d\TH:i:s\Z', $generatedAt),
        gmdate('Y-m-d\TH:i:s\Z', (int) $scopeState->last_generated_at)
      );
      if (!$dryRun) {
        $this->writeLog($streamId, $stream['category'], $batchId, $contentHash, $scopeKey, $generatedAt, 'stale_rejected', 0, count($quarantineRows), 0, $msg, '');
      }
      return [
        'http_status' => 409,
        'status' => 'stale_rejected',
        'stream' => $streamId,
        'batch_id' => $batchId,
        'scope_key' => $scopeKey,
        'message' => $msg,
      ];
    }

    if (!$dryRun && !$force && $scopeState && hash_equals((string) $scopeState->last_content_hash, $contentHash)) {
      $durationMs = (int) round((microtime(TRUE) - $t0) * 1000);
      $msg = 'Данные идентичны предыдущему пакету (short-circuit по sha256).';
      $this->writeLog($streamId, $stream['category'], $batchId, $contentHash, $scopeKey, $generatedAt, 'unchanged', 0, count($quarantineRows), $durationMs, $msg, '');
      return [
        'http_status' => 200,
        'status' => 'unchanged',
        'stream' => $streamId,
        'batch_id' => $batchId,
        'scope_key' => $scopeKey,
        'records_processed' => 0,
        'quarantined_count' => count($quarantineRows),
        'duration_ms' => $durationMs,
        'message' => $msg,
      ];
    }

    // 3. Расчёт контрольной суммы пакета и снимка «до» (Data Diff + Anomaly Check).
    $before = $this->writer->measureScopeSnapshot($streamId, $envelope, $company);
    $incomingSum = $this->calculateIncomingSum($streamId, $validRows);
    $declaredSum = isset($envelope['controls']['sum_amount']) ? (float) $envelope['controls']['sum_amount'] : NULL;

    if ($declaredSum !== NULL && abs($incomingSum - $declaredSum) > self::SUM_TOLERANCE) {
      $warnings[] = sprintf(
        'Расхождение контрольной суммы controls.sum_amount (1С=%.2f, валидных строк=%.2f, разница=%.2f).',
        $declaredSum,
        $incomingSum,
        $incomingSum - $declaredSum
      );
    }

    if ($before['sum'] > 100.0 && $incomingSum > 0.0) {
      $ratio = $incomingSum / $before['sum'];
      if ($ratio >= 10.0 || $ratio <= 0.1) {
        $warnings[] = sprintf(
          'Аномальное изменение объёма в срезе %s: было %.2f, стало %.2f (коэффициент %.2fx).',
          $scopeKey,
          $before['sum'],
          $incomingSum,
          $ratio
        );
      }
    }

    if ($dryRun) {
      return [
        'http_status' => 200,
        'status' => 'dry_run',
        'stream' => $streamId,
        'batch_id' => $batchId,
        'scope_key' => $scopeKey,
        'valid_count' => count($validRows),
        'quarantined_count' => count($quarantineRows),
        'quarantine_preview' => array_slice($quarantineRows, 0, 20),
        'diff_preview' => [
          'before_rows' => $before['rows'],
          'before_sum' => $before['sum'],
          'after_rows_estimate' => count($validRows),
          'after_sum_estimate' => round($incomingSum, 2),
        ],
        'warnings' => $warnings,
        'message' => 'Dry-run проверка выполнена успешно, изменения в БД не записывались.',
      ];
    }

    // 4. Транзакционная запись под блокировкой на конкретный scope_key.
    $lockName = 'puls_ingest_v2:' . md5($scopeKey);
    if (!$this->lock->acquire($lockName, 120.0)) {
      return [
        'http_status' => 423,
        'status' => 'locked',
        'stream' => $streamId,
        'batch_id' => $batchId,
        'scope_key' => $scopeKey,
        'message' => 'Параллельная обработка этого же среза данных уже выполняется. Повторите запрос позже.',
      ];
    }

    $this->dataHelper->resetBatchTracking();
    $tx = $this->database->startTransaction();
    try {
      $processed = $this->writer->write($streamId, $envelope, $validRows, $company);
      $after = $this->writer->measureScopeSnapshot($streamId, $envelope, $company);
      $missingRefs = $this->dataHelper->getCreatedStubs();

      $diff = [
        'before_rows' => $before['rows'],
        'after_rows' => $after['rows'] > 0 ? $after['rows'] : $processed,
        'before_sum' => $before['sum'],
        'after_sum' => $after['sum'] > 0 ? $after['sum'] : round($incomingSum, 2),
        'delta_sum' => round(($after['sum'] > 0 ? $after['sum'] : $incomingSum) - $before['sum'], 2),
      ];
      $diffText = $this->formatDiffSummary($stream['category'], $diff, $processed, $missingRefs, $warnings);

      $this->upsertScopeState($scopeKey, $streamId, $company ? (int) $company->id : 0, $batchId, $generatedAt, $contentHash, $processed, $incomingSum);
      unset($tx);
    }
    catch (\Throwable $e) {
      try {
        $tx->rollBack();
      }
      catch (\Throwable) {
        // Откат транзакции уже завершён.
      }
      $this->lock->release($lockName);

      $durationMs = (int) round((microtime(TRUE) - $t0) * 1000);
      $this->loggerFactory->get('puls_import')->error('Ошибка API v2 @stream (batch @batch): @msg', [
        '@stream' => $streamId,
        '@batch' => $batchId,
        '@msg' => $e->getMessage(),
      ]);
      $this->writeLog($streamId, $stream['category'], $batchId, $contentHash, $scopeKey, $generatedAt, 'fail', 0, count($quarantineRows), $durationMs, $e->getMessage(), '');

      return [
        'http_status' => 500,
        'status' => 'fail',
        'stream' => $streamId,
        'batch_id' => $batchId,
        'scope_key' => $scopeKey,
        'message' => $e->getMessage(),
      ];
    }

    $this->lock->release($lockName);

    $durationMs = (int) round((microtime(TRUE) - $t0) * 1000);
    $message = $missingRefs !== []
      ? sprintf('Импортировано: %d. Карантин: %d. Недостающие справочники (заглушки): %d.', $processed, count($quarantineRows), count($missingRefs))
      : sprintf('Импортировано: %d. Карантин: %d.', $processed, count($quarantineRows));

    $logId = $this->writeLog($streamId, $stream['category'], $batchId, $contentHash, $scopeKey, $generatedAt, 'success', $processed, count($quarantineRows), $durationMs, $message, $diffText);

    if ($quarantineRows !== []) {
      $this->saveQuarantineRows($logId, $batchId, $streamId, $quarantineRows);
    }

    $this->invalidateCacheTags($stream, $company);

    return [
      'http_status' => 200,
      'status' => 'success',
      'stream' => $streamId,
      'batch_id' => $batchId,
      'log_id' => $logId,
      'scope_key' => $scopeKey,
      'records_processed' => $processed,
      'quarantined_count' => count($quarantineRows),
      'missing_refs' => $missingRefs,
      'diff' => $diff,
      'warnings' => $warnings,
      'duration_ms' => $durationMs,
      'message' => $message,
    ];
  }

  /**
   * Строит уникальный ключ среза (scope_key), изолирующий исторические периоды от текущих.
   *
   * @param array<string, mixed> $stream
   * @param array<string, mixed> $envelope
   */
  public function buildScopeKey(string $streamId, array $stream, array $envelope, ?object $company): string {
    $source = $envelope['source'] ?? [];
    $scope = $envelope['scope'] ?? [];
    $compKey = $company ? (string) $company->code : (!empty($source['inn']) ? trim((string) $source['inn']) : 'global');
    $sys = strtolower(trim((string) ($source['system'] ?? 'erp')));
    $mode = trim((string) ($scope['mode'] ?? 'full_replace'));

    if ($stream['category'] === 'dictionary') {
      return mb_substr(sprintf('%s:%s:%s:%s', $streamId, $compKey, $sys, $mode), 0, 191);
    }

    [$dateFrom, $dateTo] = $this->writer->resolvePeriodRange($scope);
    $periodKey = !empty($scope['month'])
      ? trim((string) $scope['month'])
      : ($dateFrom !== NULL ? ($dateFrom === $dateTo ? $dateFrom : $dateFrom . '..' . $dateTo) : 'all');

    if ($streamId === 'debt_realization' || $streamId === 'registrations') {
      $periodKey = 'snapshot';
    }
    elseif ($streamId === 'remains' && $mode === 'full_replace') {
      $periodKey = 'snapshot';
    }

    $subScope = match ($streamId) {
      'cash_flow' => strtolower(trim((string) ($scope['flow_dir'] ?? 'in'))),
      'production' => strtolower(trim((string) ($scope['granularity'] ?? 'company'))),
      'kpi_metrics' => trim((string) ($scope['metric_code'] ?? ($envelope['rows'][0]['metric_code'] ?? 'mixed'))),
      default => 'main',
    };

    $recordType = $this->dataHelper->resolveRecordType($scope['record_type'] ?? 'fact');
    return mb_substr(sprintf('%s:%s:%s:%s:%s:%s', $streamId, $compKey, $sys, $recordType, $subScope, $periodKey), 0, 191);
  }

  /**
   * Находит компанию по ИНН или названию из блока source конверта.
   *
   * @param array<string, mixed> $envelope
   */
  private function resolveEnvelopeCompany(array $envelope): ?object {
    $source = $envelope['source'] ?? [];
    $inn = trim((string) ($source['inn'] ?? ''));
    if ($inn !== '') {
      $byInn = $this->dataHelper->resolveCompanyByInn($inn);
      if ($byInn !== NULL) {
        return $byInn;
      }
    }
    $name = trim((string) ($source['company_name'] ?? ''));
    return $name !== '' ? $this->dataHelper->resolveCompanyByName($name) : NULL;
  }

  /**
   * Считает контрольную сумму валидных строк в зависимости от потока.
   *
   * @param array<int, array<string, mixed>> $validRows
   */
  private function calculateIncomingSum(string $streamId, array $validRows): float {
    $field = match ($streamId) {
      'shipments', 'cash_flow' => 'amount',
      'production' => 'quantity',
      'kpi_metrics' => 'value_money',
      'debt_realization' => 'debt_amount',
      'remains' => 'quantity',
      'analog_prices' => 'price',
      'bank_docs' => 'income',
      default => NULL,
    };
    if ($field === NULL) {
      return 0.0;
    }

    $sum = 0.0;
    foreach ($validRows as $row) {
      $sum += $this->dataHelper->parseNumber($row[$field] ?? 0);
    }
    return round($sum, 2);
  }

  /**
   * Формирует человекочитаемую сводку изменений для журнала.
   *
   * @param array<string, int|float> $diff
   * @param array<int, string> $missingRefs
   * @param array<int, string> $warnings
   */
  private function formatDiffSummary(string $category, array $diff, int $processed, array $missingRefs, array $warnings): string {
    $parts = [];
    if ($category === 'dictionary') {
      $parts[] = sprintf('строк: %d', $processed);
    }
    else {
      $parts[] = sprintf('строк: %d → %d', $diff['before_rows'], $diff['after_rows']);
      if ($diff['before_sum'] != 0.0 || $diff['after_sum'] != 0.0) {
        $parts[] = sprintf('сумма: %.2f → %.2f (Δ %+.2f)', $diff['before_sum'], $diff['after_sum'], $diff['delta_sum']);
      }
    }
    if ($missingRefs !== []) {
      $parts[] = 'заглушек: ' . count($missingRefs);
    }
    if ($warnings !== []) {
      $parts[] = implode(' ', $warnings);
    }
    return implode(' | ', $parts);
  }

  /**
   * Обновляет состояние среза в puls_import_scope_state.
   */
  private function upsertScopeState(
    string $scopeKey,
    string $streamId,
    int $companyId,
    string $batchId,
    int $generatedAt,
    string $contentHash,
    int $recordsCount,
    float $controlSum,
  ): void {
    $this->database->merge('puls_import_scope_state')
      ->keys(['scope_key' => $scopeKey])
      ->fields([
        'stream_id' => mb_substr($streamId, 0, 64),
        'company_id' => $companyId,
        'last_batch_id' => mb_substr($batchId, 0, 64),
        'last_generated_at' => $generatedAt,
        'last_content_hash' => mb_substr($contentHash, 0, 64),
        'last_records_count' => max(0, $recordsCount),
        'last_control_sum' => number_format($controlSum, 2, '.', ''),
        'updated_at' => time(),
      ])
      ->execute();
  }

  /**
   * Сохраняет отбракованные строки в таблицу puls_import_quarantine.
   *
   * @param array<int, array{row_index: int, reason_code: string, reason_message: string, row_json: string}> $rows
   */
  private function saveQuarantineRows(int $logId, string $batchId, string $streamId, array $rows): void {
    $now = time();
    foreach (array_chunk($rows, 200) as $chunk) {
      $insert = $this->database->insert('puls_import_quarantine')
        ->fields(['log_id', 'batch_id', 'stream_id', 'row_index', 'reason_code', 'reason_message', 'row_json', 'status', 'created_at']);
      foreach ($chunk as $item) {
        $insert->values([
          'log_id' => $logId,
          'batch_id' => mb_substr($batchId, 0, 64),
          'stream_id' => mb_substr($streamId, 0, 64),
          'row_index' => $item['row_index'],
          'reason_code' => $item['reason_code'],
          'reason_message' => $item['reason_message'],
          'row_json' => $item['row_json'],
          'status' => 'open',
          'created_at' => $now,
        ]);
      }
      $insert->execute();
    }
  }

  /**
   * Записывает строку результата в puls_import_log и возвращает её ID.
   */
  private function writeLog(
    string $streamId,
    string $queueGroup,
    string $batchId,
    string $contentHash,
    string $scopeKey,
    int $generatedAt,
    string $status,
    int $records,
    int $quarantined,
    int $durationMs,
    string $message,
    string $diffSummary,
  ): int {
    return (int) $this->database->insert('puls_import_log')
      ->fields([
        'stream_id' => mb_substr($streamId, 0, 64),
        'queue_group' => mb_substr($queueGroup, 0, 16),
        'protocol_version' => 'v2',
        'batch_id' => mb_substr($batchId, 0, 64),
        'content_hash' => mb_substr($contentHash, 0, 64),
        'scope_key' => mb_substr($scopeKey, 0, 191),
        'generated_at' => max(0, $generatedAt),
        'filename' => mb_substr($batchId . '.json', 0, 255),
        'status' => mb_substr($status, 0, 16),
        'records_processed' => max(0, $records),
        'quarantined_count' => max(0, $quarantined),
        'duration_ms' => max(0, $durationMs),
        'message' => $message,
        'diff_summary' => $diffSummary,
        'archive_path' => '',
        'created_at' => time(),
      ])
      ->execute();
  }

  /**
   * Сбрасывает гранулярные кэш-теги для таблиц потока и компании.
   *
   * @param array<string, mixed> $stream
   */
  private function invalidateCacheTags(array $stream, ?object $company): void {
    $tags = [
      'puls:import',
      'puls:stream:' . (string) $stream['id'],
    ];
    foreach ($stream['writes'] ?? [] as $rule) {
      if (!empty($rule['table'])) {
        $tags[] = 'puls:table:' . (string) $rule['table'];
      }
    }
    if ($company && !empty($company->code)) {
      $tags[] = 'puls:company:' . (string) $company->code;
    }

    $this->cacheTagsInvalidator->invalidateTags(array_values(array_unique($tags)));
  }

}
