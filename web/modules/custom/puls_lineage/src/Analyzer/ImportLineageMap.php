<?php

declare(strict_types=1);

namespace Drupal\puls_lineage\Analyzer;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\File\FileSystemInterface;
use Drupal\puls_import\Service\DictionaryImportHandler;
use Drupal\puls_import\Service\FactImportHandler;
use Drupal\puls_import\Service\ImportPipelineService;
use Drupal\puls_import\Service\ImportStreamRegistry;
use Drupal\puls_import\Service\RegistryImportHandler;

//<editor-fold defaultstate="collapsed" desc="Описание: автоматическая карта связи таблиц БД с потоками 1С и файлами импорта">
// Назначение: связывает таблицы и селекторы, выявленные в SQL виджета, с потоками из
// ImportStreamRegistry (26 потоков scrum_*.json).
// Работает в два уровня:
// 1) Декларативная карта: берёт ключ 'writes' из определения потока в ImportStreamRegistry;
// 2) Автоматический fallback для новых потоков без 'writes': через ReflectionMethod
//    сканирует исходный PHP-код метода-обработчика на вызовы таблиц puls_* и фильтров.
// Для найденных потоков подтягивает последние реальные загрузки из puls_import_log и
// проверяет наличие ожидающих файлов в корне каталога обмена (private://exchange).
//</editor-fold>

/**
 * Построитель связи «таблица/метрика БД -> поток 1С -> реальные файлы импорта».
 */
final class ImportLineageMap {

  private const CACHE_CID = 'puls_lineage:import_stream_map';

  /**
   * Карта известных ID сервисов-обработчиков импорта на их классы.
   *
   * @var array<string, class-string>
   */
  private const HANDLER_CLASSES = [
    'puls_import.dictionary_handler' => DictionaryImportHandler::class,
    'puls_import.fact_handler' => FactImportHandler::class,
    'puls_import.registry_handler' => RegistryImportHandler::class,
  ];

  public function __construct(
    private readonly ImportStreamRegistry $streamRegistry,
    private readonly ImportPipelineService $importPipeline,
    private readonly Connection $database,
    private readonly FileSystemInterface $fileSystem,
    private readonly CacheBackendInterface $cache,
  ) {}

  /**
   * Подбирает потоки 1С-импорта (отдельно факты и справочники) и обогащает их логами.
   *
   * @param array<int, array<string, mixed>> $fact_tables
   * @param array<int, array<string, mixed>> $dictionary_tables
   * @param array<int, string> $company_codes
   *
   * @return array{fact_streams: array<int, array<string, mixed>>, dictionary_streams: array<int, array<string, mixed>>}
   */
  public function matchStreams(array $fact_tables, array $dictionary_tables, array $company_codes = []): array {
    $catalog = $this->getStreamCatalog();
    $exchange_base = $this->importPipeline->getExchangeBase();
    $pending_files = $this->listPendingRootFiles($exchange_base);

    $fact_matches = $this->findMatchingStreams($catalog, $fact_tables, 'last_queue', $company_codes);
    $dict_matches = $this->findMatchingStreams($catalog, $dictionary_tables, 'first_queue', $company_codes);

    // Некоторые справочники (например, puls_direction) могут наполняться несколькими потоками — берём точные.
    $all_stream_ids = array_unique(array_merge(array_keys($fact_matches), array_keys($dict_matches)));
    $logs_by_stream = $this->fetchRecentLogs($all_stream_ids, 5);

    $enrich = function (array $matched) use ($logs_by_stream, $pending_files): array {
      $items = [];
      foreach ($matched as $sid => $entry) {
        $stream = $entry['stream'];
        $mask = (string) ($stream['mask'] ?? '');
        $queued = [];
        if ($mask !== '') {
          foreach ($pending_files as $fname) {
            if (@preg_match($mask, $fname) === 1) {
              $queued[] = $fname;
            }
          }
        }

        $items[] = [
          'id' => $sid,
          'title' => (string) ($stream['title'] ?? $sid),
          'queue' => (string) ($stream['queue'] ?? 'last_queue'),
          'mask' => $mask,
          'archive' => (string) ($stream['archive'] ?? ''),
          'handler' => (string) ($stream['handler_location'] ?? ($stream['service'] . '::' . $stream['method'])),
          'mapping_mode' => $stream['mapping_mode'],
          'matched_tables' => array_values($entry['matched_tables']),
          'recent_logs' => $logs_by_stream[$sid] ?? [],
          'pending_count' => count($queued),
          'pending_files' => array_slice($queued, 0, 5),
        ];
      }
      return $items;
    };

    return [
      'fact_streams' => $enrich($fact_matches),
      'dictionary_streams' => $enrich($dict_matches),
    ];
  }

  /**
   * Подбирает потоки 1С для одного конкретного среза БД (таблица + точные селекторы) с последним файлом.
   *
   * @param array<string, array<int, mixed>> $slice_selectors
   * @param array<int, string> $company_codes
   *
   * @return array<int, array<string, mixed>>
   */
  public function findStreamsForSlice(string $table, array $slice_selectors, array $company_codes = []): array {
    $catalog = $this->getStreamCatalog();
    $matched = [];

    foreach ($catalog as $stream) {
      if (!$this->streamMatchesCompany($stream, $company_codes)) {
        continue;
      }
      if (!$this->streamMatchesTable($stream['writes'] ?? [], $table, $slice_selectors)) {
        continue;
      }
      $matched[(string) $stream['id']] = $stream;
    }

    if ($matched === []) {
      return [];
    }

    $logs = $this->fetchRecentLogs(array_keys($matched), 1);
    $items = [];
    foreach ($matched as $sid => $stream) {
      $recent = $logs[$sid] ?? [];
      $items[] = [
        'id' => $sid,
        'title' => (string) ($stream['title'] ?? $sid),
        'queue' => (string) ($stream['queue'] ?? 'last_queue'),
        'mask' => (string) ($stream['mask'] ?? ''),
        'archive' => (string) ($stream['archive'] ?? ''),
        'handler' => (string) ($stream['handler_location'] ?? ($stream['service'] . '::' . $stream['method'])),
        'last_log' => $recent[0] ?? NULL,
      ];
    }

    return $items;
  }

  /**
   * Возвращает кэшированный каталог потоков с разрешёнными целями записи и путями к обработчикам.
   *
   * @return array<int, array<string, mixed>>
   */
  public function getStreamCatalog(): array {
    $cached = $this->cache->get(self::CACHE_CID);
    if ($cached && is_array($cached->data)) {
      return $cached->data;
    }

    $app_root = defined('DRUPAL_ROOT') ? str_replace('\\', '/', DRUPAL_ROOT) . '/' : '';
    $catalog = [];

    foreach ($this->streamRegistry->getStreams() as $stream) {
      $service_id = (string) ($stream['service'] ?? '');
      $method = (string) ($stream['method'] ?? '');
      $handler_class = $this->resolveHandlerClass($service_id);
      $handler_location = $service_id . '::' . $method . '()';
      $writes = [];
      $mapping_mode = 'declarative';

      if ($handler_class !== NULL && method_exists($handler_class, $method)) {
        $ref = new \ReflectionMethod($handler_class, $method);
        $file = str_replace('\\', '/', (string) $ref->getFileName());
        if ($app_root !== '' && str_starts_with($file, $app_root)) {
          $file = substr($file, strlen($app_root));
        }
        $short_class = substr($handler_class, (int) strrpos($handler_class, '\\') + 1);
        $handler_location = sprintf('%s::%s() (%s:%d)', $short_class, $method, $file, $ref->getStartLine());
      }

      if (!empty($stream['writes']) && is_array($stream['writes'])) {
        $writes = $stream['writes'];
      }
      else {
        $mapping_mode = 'auto_reflection';
        if ($handler_class !== NULL) {
          $writes = $this->inferWritesByReflection($handler_class, $method);
        }
      }

      $stream['writes'] = $writes;
      $stream['mapping_mode'] = $mapping_mode;
      $stream['handler_location'] = $handler_location;
      $catalog[] = $stream;
    }

    $this->cache->set(self::CACHE_CID, $catalog);
    return $catalog;
  }

  /**
   * Подбирает потоки заданной очереди по списку использованных таблиц, селекторов и кодов компаний.
   *
   * @param array<int, array<string, mixed>> $catalog
   * @param array<int, array<string, mixed>> $tables
   * @param array<int, string> $company_codes
   *
   * @return array<string, array<string, mixed>>
   */
  private function findMatchingStreams(array $catalog, array $tables, string $queue, array $company_codes = []): array {
    $matched = [];

    foreach ($tables as $tbl_info) {
      $tbl_name = (string) $tbl_info['table'];
      $tbl_selectors = $tbl_info['selectors'] ?? [];

      foreach ($catalog as $stream) {
        if (($stream['queue'] ?? '') !== $queue) {
          continue;
        }
        if (!$this->streamMatchesCompany($stream, $company_codes)) {
          continue;
        }
        if (!$this->streamMatchesTable($stream['writes'] ?? [], $tbl_name, $tbl_selectors)) {
          continue;
        }
        $sid = (string) $stream['id'];
        if (!isset($matched[$sid])) {
          $matched[$sid] = [
            'stream' => $stream,
            'matched_tables' => [],
          ];
        }
        $matched[$sid]['matched_tables'][$tbl_name] = $tbl_name;
      }
    }

    return $matched;
  }

  /**
   * Проверяет, применим ли поток к указанным кодам предприятий (если поток ограничен по компаниям).
   *
   * @param array<string, mixed> $stream
   * @param array<int, string> $company_codes
   */
  private function streamMatchesCompany(array $stream, array $company_codes): bool {
    if ($company_codes === [] || in_array('gk', $company_codes, TRUE)) {
      return TRUE;
    }
    $stream_companies = $stream['company_codes'] ?? [];
    if ($stream_companies === [] || !is_array($stream_companies)) {
      return TRUE;
    }
    return array_intersect($company_codes, $stream_companies) !== [];
  }

  /**
   * Проверяет, пишет ли поток в указанную таблицу с учётом селекторов SQL-запроса.
   *
   * @param array<int, array<string, mixed>> $writes
   * @param array<string, array<int, mixed>> $tbl_selectors
   */
  private function streamMatchesTable(array $writes, string $table, array $tbl_selectors): bool {
    foreach ($writes as $rule) {
      if (($rule['table'] ?? '') !== $table) {
        continue;
      }

      // Проверяем пересечение по строковым селекторам, если они есть и в правиле потока, и в SQL виджета.
      $conflict = FALSE;
      foreach (['metric_code', 'domain', 'flow_dir', 'source_system'] as $key) {
        if (empty($rule[$key]) || empty($tbl_selectors[$key])) {
          continue;
        }
        $rule_vals = is_array($rule[$key]) ? $rule[$key] : [(string) $rule[$key]];
        $sql_vals = array_map('strval', $tbl_selectors[$key]);
        if (array_intersect($rule_vals, $sql_vals) === []) {
          $conflict = TRUE;
          break;
        }
      }

      if (!$conflict) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Автоматически определяет целевые таблицы и селекторы из исходного кода метода-обработчика.
   *
   * @param class-string $class_name
   *
   * @return array<int, array<string, mixed>>
   */
  private function inferWritesByReflection(string $class_name, string $method_name, int $depth = 0): array {
    if ($depth > 2 || !method_exists($class_name, $method_name)) {
      return [];
    }

    $ref = new \ReflectionMethod($class_name, $method_name);
    $file = $ref->getFileName();
    $start = $ref->getStartLine();
    $end = $ref->getEndLine();
    if (!$file || !$start || !$end || !is_file($file)) {
      return [];
    }

    $lines = @file($file);
    if (!is_array($lines)) {
      return [];
    }
    $body = implode('', array_slice($lines, $start - 1, $end - $start + 1));

    $tables = [];
    if (preg_match_all('/(?:insertBatch|insert|merge|delete)\(\s*[\'"](puls_[a-z0-9_]+)[\'"]/i', $body, $m)) {
      foreach ($m[1] as $tbl) {
        $tables[$tbl] = $tbl;
      }
    }

    // Если метод делегирует в другой метод того же класса.
    if ($tables === [] && preg_match_all('/\$this->([a-zA-Z0-9_]+)\s*\(/', $body, $calls)) {
      foreach ($calls[1] as $sub_method) {
        if ($sub_method !== $method_name && method_exists($class_name, $sub_method)) {
          $sub_writes = $this->inferWritesByReflection($class_name, $sub_method, $depth + 1);
          if ($sub_writes !== []) {
            return $sub_writes;
          }
        }
      }
    }

    if ($tables === []) {
      return [];
    }

    $extra = [];
    foreach (['metric_code', 'domain', 'flow_dir'] as $key) {
      if (preg_match_all('/[\'"]' . $key . '[\'"]\s*=>\s*[\'"]([a-z0-9_.]+)[\'"]/i', $body, $m)) {
        $vals = array_values(array_unique($m[1]));
        $extra[$key] = count($vals) === 1 ? $vals[0] : $vals;
      }
    }

    $result = [];
    foreach ($tables as $tbl) {
      $result[] = ['table' => $tbl] + $extra;
    }
    return $result;
  }

  /**
   * Определяет имя PHP-класса обработчика по ID сервиса Drupal.
   *
   * @return class-string|null
   */
  private function resolveHandlerClass(string $service_id): ?string {
    if (isset(self::HANDLER_CLASSES[$service_id])) {
      return self::HANDLER_CLASSES[$service_id];
    }
    if (\Drupal::hasService($service_id)) {
      $obj = \Drupal::service($service_id);
      if (is_object($obj)) {
        return $obj::class;
      }
    }
    return NULL;
  }

  /**
   * Загружает последние записи журнала импорта puls_import_log для списка потоков.
   *
   * @param array<int, string> $stream_ids
   *
   * @return array<string, array<int, array<string, mixed>>>
   */
  private function fetchRecentLogs(array $stream_ids, int $per_stream): array {
    if ($stream_ids === [] || !$this->database->schema()->tableExists('puls_import_log')) {
      return [];
    }

    $rows = $this->database->select('puls_import_log', 'l')
      ->fields('l', ['id', 'stream_id', 'filename', 'status', 'records_processed', 'duration_ms', 'message', 'archive_path', 'created_at'])
      ->condition('l.stream_id', $stream_ids, 'IN')
      ->orderBy('l.created_at', 'DESC')
      ->orderBy('l.id', 'DESC')
      ->range(0, max(20, count($stream_ids) * $per_stream * 2))
      ->execute()
      ->fetchAll();

    $grouped = [];
    foreach ($rows as $row) {
      $sid = (string) $row->stream_id;
      $grouped[$sid] ??= [];
      if (count($grouped[$sid]) >= $per_stream) {
        continue;
      }
      $grouped[$sid][] = [
        'filename' => (string) $row->filename,
        'status' => (string) $row->status,
        'records' => (int) $row->records_processed,
        'duration_ms' => (int) $row->duration_ms,
        'message' => (string) ($row->message ?? ''),
        'archive_path' => (string) $row->archive_path,
        'created_at' => (int) $row->created_at,
        'created_formatted' => $row->created_at ? date('d.m.Y H:i', (int) $row->created_at) : '—',
      ];
    }

    return $grouped;
  }

  /**
   * Возвращает список имён JSON-файлов, ожидающих обработки в корне каталога обмена.
   *
   * @return array<int, string>
   */
  private function listPendingRootFiles(string $exchange_base): array {
    $real = $this->fileSystem->realpath($exchange_base) ?: $exchange_base;
    if (!is_dir($real)) {
      return [];
    }

    $entries = @scandir($real);
    if (!is_array($entries)) {
      return [];
    }

    $files = [];
    foreach ($entries as $entry) {
      if ($entry === '.' || $entry === '..') {
        continue;
      }
      if (is_file($real . '/' . $entry) && strtolower(pathinfo($entry, PATHINFO_EXTENSION)) === 'json') {
        $files[] = $entry;
      }
    }
    sort($files);
    return $files;
  }

}
