<?php

declare(strict_types=1);

namespace Drupal\puls_import\Service;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

//<editor-fold defaultstate="collapsed" desc="Описание: оркестратор конвейера 1С JSON-импорта v1">
// Назначение: сканирует каталог обмена (по умолчанию private://exchange) с защитой от гонки записи
// (min_file_age_sec) и блокировкой параллельных запусков (Lock API), восстанавливает зависшие файлы
// из import_queue/, сортирует строго first_queue -> last_queue ДО применения batch_limit,
// выполняет импорт в транзакции БД, сбрасывает кэш-теги, архивирует и пишет журнал puls_import_log.
// Поддерживает ручной повторный прогон из архива (replayLogEntry) и ротацию старых архивов (pruneArchives).
//</editor-fold>

/**
 * Конвейер сканирования, транзакционного импорта и архивации 1С-выгрузок (v1).
 */
final class ImportPipelineService {

  private const LOCK_NAME = 'puls_import_pipeline';
  private const STUCK_QUEUE_AGE_SEC = 1800;

  public function __construct(
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly FileSystemInterface $fileSystem,
    private readonly ImportStreamRegistry $streamRegistry,
    private readonly ImportDataHelper $dataHelper,
    private readonly DictionaryImportHandler $dictionaryHandler,
    private readonly FactImportHandler $factHandler,
    private readonly RegistryImportHandler $registryHandler,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
    #[Autowire(service: 'lock')]
    private readonly LockBackendInterface $lock,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Возвращает абсолютный или URI-путь к каталогу обмена.
   */
  public function getExchangeBase(?string $customDir = NULL): string {
    if ($customDir !== NULL && trim($customDir) !== '') {
      return rtrim(str_replace('\\', '/', trim($customDir)), '/');
    }
    $uri = (string) ($this->configFactory->get('puls_import.settings')->get('exchange_uri') ?: 'private://exchange');
    return rtrim($uri, '/');
  }

  /**
   * Подготавливает служебные каталоги обмена.
   */
  public function ensureDirectories(?string $customDir = NULL): string {
    $base = $this->getExchangeBase($customDir);
    foreach ([$base, $base . '/import_queue', $base . '/success', $base . '/fail'] as $dir) {
      $this->fileSystem->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    }
    return $base;
  }

  /**
   * Подсчитывает количество ожидающих *.json-файлов в каталоге обмена (без рекурсии).
   */
  public function countPendingFiles(?string $customDir = NULL): int {
    return count($this->scanRootJsonFiles($this->getExchangeBase($customDir), 0));
  }

  /**
   * Выполняет полный цикл сканирования и импорта входящих файлов.
   *
   * @return array<string, mixed>
   */
  public function run(?string $customDir = NULL, ?int $limit = NULL, bool $ignoreMinAge = FALSE): array {
    $started = microtime(TRUE);
    if (!$this->lock->acquire(self::LOCK_NAME, 300.0)) {
      return [
        'base' => $this->getExchangeBase($customDir),
        'locked' => TRUE,
        'recovered' => 0,
        'scanned' => 0,
        'processed' => 0,
        'success' => 0,
        'failed' => 0,
        'elapsed_sec' => 0.0,
        'items' => [],
      ];
    }

    try {
      $base = $this->ensureDirectories($customDir);
      $queueDir = $base . '/import_queue';
      $config = $this->configFactory->get('puls_import.settings');
      $maxFiles = $limit ?? (int) ($config->get('batch_limit') ?: 50);
      $minAge = $ignoreMinAge ? 0 : max(0, (int) ($config->get('min_file_age_sec') ?? 3));

      // Восстанавливаем зависшие файлы из import_queue/ (старше 30 минут после сбоя PHP).
      $recovered = $this->recoverStuckQueueFiles($base, $queueDir);

      // Сканируем корень, сопоставляем со стримами и сортируем ДО применения batch_limit.
      $pending = $this->scanRootJsonFiles($base, $minAge);
      $candidates = [];
      foreach ($pending as $filePath) {
        $filename = basename($filePath);
        $stream = $this->streamRegistry->matchFilename($filename);
        if ($stream === NULL) {
          continue;
        }
        $candidates[] = [
          'source' => $filePath,
          'filename' => $filename,
          'stream' => $stream,
        ];
      }

      // Сначала все справочники (first_queue), затем факты (last_queue), внутри — по имени файла.
      usort($candidates, static function (array $a, array $b): int {
        $qa = $a['stream']['queue'] === 'first_queue' ? 0 : 1;
        $qb = $b['stream']['queue'] === 'first_queue' ? 0 : 1;
        if ($qa !== $qb) {
          return $qa <=> $qb;
        }
        return strcmp($a['filename'], $b['filename']);
      });

      $queued = [];
      foreach (array_slice($candidates, 0, $maxFiles) as $candidate) {
        $destPath = $queueDir . '/' . $candidate['filename'];
        $movedPath = $this->moveFile($candidate['source'], $destPath);
        if ($movedPath !== NULL) {
          $queued[] = [
            'path' => $movedPath,
            'filename' => $candidate['filename'],
            'stream' => $candidate['stream'],
          ];
        }
      }

      $results = [];
      $successCount = 0;
      $failCount = 0;

      foreach ($queued as $item) {
        $res = $this->processSingleFile($item['path'], $item['filename'], $item['stream'], $base);
        $results[] = $res;
        if ($res['status'] === 'success') {
          $successCount++;
        }
        else {
          $failCount++;
        }
      }

      return [
        'base' => $base,
        'locked' => FALSE,
        'recovered' => $recovered,
        'scanned' => count($pending),
        'processed' => count($results),
        'success' => $successCount,
        'failed' => $failCount,
        'elapsed_sec' => round(microtime(TRUE) - $started, 3),
        'items' => $results,
      ];
    }
    finally {
      $this->lock->release(self::LOCK_NAME);
    }
  }

  /**
   * Импортирует один вручную загруженный файл v1 из админки.
   *
   * @return array<string, mixed>
   */
  public function importUploadedFile(string $filePath, string $originalFilename): array {
    $base = $this->ensureDirectories();
    $stream = $this->streamRegistry->matchFilename($originalFilename);
    if ($stream === NULL) {
      $msg = sprintf('Имя файла "%s" не соответствует ни одной маске scrum_*.json.', $originalFilename);
      $this->writeLog('unknown', 'last_queue', $originalFilename, 'fail', 0, 0, $msg, '', 'v1', '', '', '', 0, '');
      return [
        'status' => 'fail',
        'stream_id' => 'unknown',
        'filename' => $originalFilename,
        'records' => 0,
        'message' => $msg,
        'archive_path' => '',
      ];
    }

    return $this->processSingleFile($filePath, $originalFilename, $stream, $base);
  }

  /**
   * Повторно выполняет импорт файла из архива по ID записи в журнале puls_import_log.
   *
   * @return array<string, mixed>
   */
  public function replayLogEntry(int $logId): array {
    $row = $this->database->select('puls_import_log', 'l')
      ->fields('l')
      ->condition('id', $logId)
      ->range(0, 1)
      ->execute()
      ->fetchObject();

    if (!$row) {
      return [
        'status' => 'fail',
        'stream_id' => 'unknown',
        'filename' => '',
        'records' => 0,
        'message' => sprintf('Запись журнала #%d не найдена.', $logId),
        'archive_path' => '',
      ];
    }

    $archivePath = (string) ($row->archive_path ?? '');
    $realPath = $archivePath !== '' ? ($this->fileSystem->realpath($archivePath) ?: $archivePath) : '';
    if ($realPath === '' || !is_file($realPath)) {
      return [
        'status' => 'fail',
        'stream_id' => (string) $row->stream_id,
        'filename' => (string) $row->filename,
        'records' => 0,
        'message' => sprintf('Архивный файл для записи #%d не найден (%s).', $logId, $archivePath ?: 'пусто'),
        'archive_path' => $archivePath,
      ];
    }

    $filename = (string) $row->filename;
    $stream = $this->streamRegistry->matchFilename($filename);
    if ($stream === NULL) {
      return [
        'status' => 'fail',
        'stream_id' => (string) $row->stream_id,
        'filename' => $filename,
        'records' => 0,
        'message' => sprintf('Файл "%s" не сопоставляется ни с одним потоком v1.', $filename),
        'archive_path' => $archivePath,
      ];
    }

    $base = $this->ensureDirectories();
    $tempCopy = $base . '/import_queue/replay_' . time() . '_' . $filename;
    $realDest = $this->fileSystem->realpath($base . '/import_queue') . '/replay_' . time() . '_' . $filename;
    if (!@copy($realPath, $realDest)) {
      return [
        'status' => 'fail',
        'stream_id' => $stream['id'],
        'filename' => $filename,
        'records' => 0,
        'message' => 'Не удалось скопировать архивный файл в рабочую очередь для повтора.',
        'archive_path' => $archivePath,
      ];
    }

    return $this->processSingleFile($tempCopy, $filename, $stream, $base);
  }

  /**
   * Удаляет архивы старше заданного числа дней из каталогов success/ и fail/.
   *
   * @return array{deleted_files: int, removed_dirs: int, retention_days: int}
   */
  public function pruneArchives(?int $retentionDays = NULL): array {
    $days = $retentionDays ?? max(1, (int) ($this->configFactory->get('puls_import.settings')->get('archive_retention_days') ?? 90));
    $cutoff = time() - $days * 86400;
    $base = $this->getExchangeBase();
    $deletedFiles = 0;
    $removedDirs = 0;

    foreach (['success', 'fail'] as $sub) {
      $dirUri = $base . '/' . $sub;
      $realRoot = $this->fileSystem->realpath($dirUri) ?: $dirUri;
      if (!is_dir($realRoot)) {
        continue;
      }

      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($realRoot, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
      );

      foreach ($iterator as $item) {
        /** @var \SplFileInfo $item */
        $path = $item->getPathname();
        if ($item->isFile()) {
          if ($item->getMTime() < $cutoff && @unlink($path)) {
            $deletedFiles++;
          }
        }
        elseif ($item->isDir() && $path !== $realRoot) {
          $entries = @scandir($path);
          if (is_array($entries) && count($entries) <= 2 && @rmdir($path)) {
            $removedDirs++;
          }
        }
      }
    }

    return [
      'deleted_files' => $deletedFiles,
      'removed_dirs' => $removedDirs,
      'retention_days' => $days,
    ];
  }

  /**
   * Обрабатывает один файл в транзакции БД, пишет лог и переносит файл в архив.
   *
   * @param array<string, mixed> $stream
   *
   * @return array<string, mixed>
   */
  private function processSingleFile(string $sourcePath, string $filename, array $stream, string $base): array {
    $t0 = microtime(TRUE);
    $status = 'fail';
    $records = 0;
    $message = '';
    $contentHash = '';
    $batchId = '';

    $this->dataHelper->resetBatchTracking();
    $tx = $this->database->startTransaction();
    try {
      $raw = @file_get_contents($sourcePath);
      if ($raw === FALSE) {
        throw new \RuntimeException('Не удалось прочитать файл ' . $sourcePath);
      }

      $contentHash = hash('sha256', $raw);
      $batchId = 'v1-' . substr($contentHash, 0, 12);

      $payload = $this->dataHelper->decodeJson($raw);
      $records = $this->dispatchHandler($stream, $payload);
      $status = 'success';

      $stubs = $this->dataHelper->getCreatedStubs();
      $message = $stubs !== []
        ? sprintf('Успешно импортировано записей: %d. Создано заглушек: %d.', $records, count($stubs))
        : sprintf('Успешно импортировано записей: %d.', $records);
      unset($tx);
    }
    catch (\Throwable $e) {
      try {
        $tx->rollBack();
      }
      catch (\Throwable) {
        // Откат уже выполнен или транзакция завершена.
      }
      $status = 'fail';
      $records = 0;
      $message = $e->getMessage();
      $this->loggerFactory->get('puls_import')->error('Ошибка импорта @file (@stream): @msg', [
        '@file' => $filename,
        '@stream' => $stream['id'],
        '@msg' => $message,
      ]);
    }

    if ($status === 'success') {
      $this->invalidateStreamCacheTags($stream);
    }

    $durationMs = (int) round((microtime(TRUE) - $t0) * 1000);
    $archiveSub = ($status === 'success' ? 'success' : 'fail')
      . '/' . $stream['archive'] . '/' . gmdate('Y/m/d');
    $archiveDir = $base . '/' . $archiveSub;
    $this->fileSystem->prepareDirectory($archiveDir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

    $archivedPath = $this->moveFile($sourcePath, $archiveDir . '/' . $filename) ?? '';

    $this->writeLog(
      $stream['id'],
      $stream['queue'],
      $filename,
      $status,
      $records,
      $durationMs,
      $message,
      $archivedPath,
      'v1',
      $batchId,
      $contentHash,
      'v1:' . $stream['id'],
      0,
      ''
    );

    return [
      'status' => $status,
      'stream_id' => $stream['id'],
      'queue' => $stream['queue'],
      'batch_id' => $batchId,
      'filename' => $filename,
      'records' => $records,
      'duration_ms' => $durationMs,
      'message' => $message,
      'archive_path' => $archivedPath,
    ];
  }

  /**
   * Сбрасывает гранулярные кэш-теги таблиц и компаний после успешного импорта потока.
   *
   * @param array<string, mixed> $stream
   */
  private function invalidateStreamCacheTags(array $stream): void {
    $tags = [
      'puls:import',
      'puls:stream:' . (string) $stream['id'],
    ];

    foreach ($stream['writes'] ?? [] as $rule) {
      if (!empty($rule['table'])) {
        $tags[] = 'puls:table:' . (string) $rule['table'];
      }
    }
    foreach ($stream['company_codes'] ?? [] as $code) {
      $tags[] = 'puls:company:' . (string) $code;
    }

    $this->cacheTagsInvalidator->invalidateTags(array_values(array_unique($tags)));
  }

  /**
   * Возвращает зависшие в import_queue/ файлы обратно в корень каталога обмена.
   */
  private function recoverStuckQueueFiles(string $base, string $queueDir): int {
    $realQueue = $this->fileSystem->realpath($queueDir) ?: $queueDir;
    if (!is_dir($realQueue)) {
      return 0;
    }

    $entries = @scandir($realQueue);
    if (!is_array($entries)) {
      return 0;
    }

    $recovered = 0;
    $cutoff = time() - self::STUCK_QUEUE_AGE_SEC;
    foreach ($entries as $entry) {
      if ($entry === '.' || $entry === '..') {
        continue;
      }
      $full = $realQueue . '/' . $entry;
      if (!is_file($full) || strtolower(pathinfo($entry, PATHINFO_EXTENSION)) !== 'json') {
        continue;
      }
      $mtime = @filemtime($full) ?: 0;
      if ($mtime > 0 && $mtime < $cutoff) {
        $targetName = str_starts_with($entry, 'replay_') ? preg_replace('/^replay_\d+_/', '', $entry) : $entry;
        if ($this->moveFile($queueDir . '/' . $entry, $base . '/' . $targetName) !== NULL) {
          $recovered++;
        }
      }
    }

    return $recovered;
  }

  /**
   * Вызывает метод соответствующего сервиса-обработчика.
   *
   * @param array<string, mixed> $stream
   * @param array<string, mixed> $payload
   */
  private function dispatchHandler(array $stream, array $payload): int {
    $handler = match ($stream['service']) {
      'puls_import.dictionary_handler' => $this->dictionaryHandler,
      'puls_import.fact_handler' => $this->factHandler,
      'puls_import.registry_handler' => $this->registryHandler,
      default => throw new \RuntimeException('Неизвестный сервис-обработчик: ' . $stream['service']),
    };

    $method = $stream['method'];
    if (!method_exists($handler, $method)) {
      throw new \RuntimeException(sprintf('Метод %s::%s не найден.', $handler::class, $method));
    }

    return (int) $handler->{$method}($payload);
  }

  /**
   * Сканирует корень каталога обмена без рекурсии по архивам, фильтруя незавершённые файлы.
   *
   * @return array<int, string>
   */
  private function scanRootJsonFiles(string $base, int $minAgeSec = 3): array {
    $realBase = $this->fileSystem->realpath($base) ?: $base;
    if (!is_dir($realBase)) {
      return [];
    }

    $entries = @scandir($realBase);
    if (!is_array($entries)) {
      return [];
    }

    $cutoff = time() - $minAgeSec;
    $files = [];
    foreach ($entries as $entry) {
      if ($entry === '.' || $entry === '..') {
        continue;
      }
      if (str_ends_with($entry, '.tmp') || str_ends_with($entry, '.part')) {
        continue;
      }
      $full = $realBase . '/' . $entry;
      if (!is_file($full) || strtolower(pathinfo($entry, PATHINFO_EXTENSION)) !== 'json') {
        continue;
      }
      if ($minAgeSec > 0) {
        $mtime = @filemtime($full) ?: 0;
        if ($mtime > $cutoff) {
          continue;
        }
      }
      $files[] = $base . '/' . $entry;
    }
    sort($files);
    return $files;
  }

  /**
   * Безопасно перемещает файл через Drupal FileSystem.
   */
  private function moveFile(string $src, string $dest): ?string {
    try {
      return $this->fileSystem->move($src, $dest, FileExists::Rename);
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Записывает строку результата импорта в puls_import_log.
   */
  private function writeLog(
    string $streamId,
    string $queueGroup,
    string $filename,
    string $status,
    int $records,
    int $durationMs,
    string $message,
    string $archivePath,
    string $protocolVersion = 'v1',
    string $batchId = '',
    string $contentHash = '',
    string $scopeKey = '',
    int $quarantinedCount = 0,
    string $diffSummary = '',
  ): void {
    $this->database->insert('puls_import_log')
      ->fields([
        'stream_id' => mb_substr($streamId, 0, 64),
        'queue_group' => mb_substr($queueGroup, 0, 16),
        'protocol_version' => mb_substr($protocolVersion, 0, 8),
        'batch_id' => mb_substr($batchId, 0, 64),
        'content_hash' => mb_substr($contentHash, 0, 64),
        'scope_key' => mb_substr($scopeKey, 0, 191),
        'generated_at' => 0,
        'filename' => mb_substr($filename, 0, 255),
        'status' => mb_substr($status, 0, 16),
        'records_processed' => max(0, $records),
        'quarantined_count' => max(0, $quarantinedCount),
        'duration_ms' => max(0, $durationMs),
        'message' => $message,
        'diff_summary' => $diffSummary,
        'archive_path' => mb_substr($archivePath, 0, 512),
        'created_at' => time(),
      ])
      ->execute();
  }

}
