<?php

declare(strict_types=1);

namespace Drupal\puls_import\Drush\Commands;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\puls_import\Service\ImportDataHelper;
use Drupal\puls_import\Service\ImportPipelineService;
use Drupal\puls_import\Service\ImportSlaService;
use Drupal\puls_import\Service\V2\IngestV2Service;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Psr\Container\ContainerInterface;

/**
 * Drush-команды управления конвейером 1С JSON-импорта (v1 и API v2).
 */
final class PulsImportCommands extends DrushCommands {

  public function __construct(
    private readonly ImportPipelineService $pipeline,
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ImportSlaService $slaService,
    private readonly IngestV2Service $ingestV2,
    private readonly ImportDataHelper $dataHelper,
  ) {
    parent::__construct();
  }

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_import.pipeline'),
      $container->get('database'),
      $container->get('config.factory'),
      $container->get('puls_import.sla_service'),
      $container->get('puls_import.v2_service'),
      $container->get('puls_import.data_helper'),
    );
  }

  /**
   * Запускает сканирование каталога обмена и импорт входящих scrum_*.json.
   */
  #[CLI\Command(name: 'puls:import-run', aliases: ['pimp'])]
  #[CLI\Option(name: 'dir', description: 'Пользовательский путь к каталогу обмена (переопределяет настройки).')]
  #[CLI\Option(name: 'limit', description: 'Максимальное количество файлов за один запуск.')]
  #[CLI\Option(name: 'ignore-age', description: 'Игнорировать минимальный возраст файла min_file_age_sec.')]
  #[CLI\Usage(name: 'drush puls:import-run', description: 'Запускает конвейер импорта 1С из private://exchange.')]
  public function importRun(array $options = ['dir' => '', 'limit' => 0, 'ignore-age' => FALSE]): int {
    $dir = trim((string) ($options['dir'] ?? ''));
    $limit = (int) ($options['limit'] ?? 0);
    $ignoreAge = !empty($options['ignore-age']);

    $res = $this->pipeline->run($dir !== '' ? $dir : NULL, $limit > 0 ? $limit : NULL, $ignoreAge);
    if (!empty($res['locked'])) {
      $this->io()->warning('Конвейер уже выполняется другим процессом.');
      return self::EXIT_FAILURE;
    }

    $this->io()->title('Конвейер 1С-импорта Puls');
    $this->io()->text(sprintf(
      'Каталог: %s | Найдено JSON: %d | Восстановлено: %d | Обработано: %d | Успешно: %d | Ошибок: %d | Время: %s с',
      $res['base'],
      $res['scanned'],
      $res['recovered'] ?? 0,
      $res['processed'],
      $res['success'],
      $res['failed'],
      $res['elapsed_sec']
    ));

    if ($res['items'] !== []) {
      $rows = array_map(static fn(array $item): array => [
        $item['filename'],
        $item['stream_id'],
        $item['queue'],
        $item['status'] === 'success' ? '<info>OK</info>' : '<error>ОШИБКА</error>',
        (string) $item['records'],
        $item['duration_ms'] . ' мс',
        $item['message'],
      ], $res['items']);
      $this->io()->table(['Файл', 'Поток', 'Очередь', 'Статус', 'Записей', 'Время', 'Сообщение'], $rows);
    }

    return $res['failed'] > 0 ? self::EXIT_FAILURE : self::EXIT_SUCCESS;
  }

  /**
   * Показывает текущее состояние очереди обмена и последние записи журнала.
   */
  #[CLI\Command(name: 'puls:import-status', aliases: ['pimp-st'])]
  public function importStatus(): int {
    $pending = $this->pipeline->countPendingFiles();
    $config = $this->configFactory->get('puls_import.settings');
    $enabled = (bool) $config->get('enabled');
    $apiEnabled = (bool) ($config->get('api_v2_enabled') ?? TRUE);
    $sla = $this->slaService->getSummaryCounts();

    $this->io()->title('Состояние 1С-импорта Puls');
    $this->io()->text(sprintf(
      'Автоимпорт v1 (cron): %s | API v2: %s | Ожидает файлов: %d | Карантин (open): %d | Просрочено SLA: %d',
      $enabled ? 'ВКЛЮЧЁН' : 'ВЫКЛЮЧЕН',
      $apiEnabled ? 'ВКЛЮЧЁН' : 'ВЫКЛЮЧЕН',
      $pending,
      $sla['open_quarantine_total'],
      $sla['overdue']
    ));

    $logs = $this->database->select('puls_import_log', 'l')
      ->fields('l', ['id', 'created_at', 'protocol_version', 'stream_id', 'filename', 'status', 'records_processed', 'quarantined_count', 'message'])
      ->orderBy('id', 'DESC')
      ->range(0, 15)
      ->execute()
      ->fetchAll();

    if ($logs !== []) {
      $rows = array_map(static fn(object $row): array => [
        (string) $row->id,
        date('d.m.Y H:i:s', (int) $row->created_at),
        (string) ($row->protocol_version ?? 'v1'),
        $row->stream_id,
        $row->filename,
        $row->status,
        (string) $row->records_processed,
        (string) ($row->quarantined_count ?? 0),
        mb_substr((string) ($row->message ?? ''), 0, 70),
      ], $logs);
      $this->io()->table(['ID', 'Время', 'Прот.', 'Поток', 'Файл', 'Статус', 'Записей', 'Карантин', 'Сообщение'], $rows);
    }

    return self::EXIT_SUCCESS;
  }

  /**
   * Показывает отчёт SLA свежести всех 16 канонических потоков.
   */
  #[CLI\Command(name: 'puls:import-sla', aliases: ['pimp-sla'])]
  public function importSla(): int {
    $rows = [];
    foreach ($this->slaService->getSlaReport() as $item) {
      $statusTag = match ($item['status']) {
        'ok' => '<info>OK</info>',
        'warning' => '<comment>WARN</comment>',
        'overdue' => '<error>OVERDUE</error>',
        default => 'NEVER',
      };
      $rows[] = [
        $item['id'],
        $item['category'],
        $item['protocol'],
        $item['sla_hours'] . ' ч',
        $item['age_hours'] !== NULL ? $item['age_hours'] . ' ч' : '—',
        $item['last_success_formatted'],
        (string) $item['last_records'],
        (string) $item['open_quarantine'],
        $statusTag,
      ];
    }

    $this->io()->title('Мониторинг свежести SLA потоков 1С (v2 + legacy v1)');
    $this->io()->table(['Поток', 'Тип', 'Прот.', 'SLA', 'Возраст', 'Последний успех', 'Записей', 'Карантин', 'Статус'], $rows);
    return self::EXIT_SUCCESS;
  }

  /**
   * Повторно запускает импорт архивного файла по ID записи журнала.
   */
  #[CLI\Command(name: 'puls:import-replay', aliases: ['pimp-replay'])]
  #[CLI\Argument(name: 'log_id', description: 'ID записи в журнале puls_import_log.')]
  public function importReplay(int $log_id): int {
    $res = $this->pipeline->replayLogEntry($log_id);
    if ($res['status'] === 'success') {
      $this->io()->success(sprintf('Запись #%d (%s) повторно импортирована: %s', $log_id, $res['filename'], $res['message']));
      return self::EXIT_SUCCESS;
    }

    $this->io()->error(sprintf('Ошибка повтора #%d: %s', $log_id, $res['message']));
    return self::EXIT_FAILURE;
  }

  /**
   * Тестирует локальный JSON-файл в формате конверта v2 через IngestV2Service.
   */
  #[CLI\Command(name: 'puls:import-test-v2', aliases: ['pimp-v2'])]
  #[CLI\Argument(name: 'stream', description: 'ID канонического потока v2 (например, shipments, kpi_metrics).')]
  #[CLI\Argument(name: 'file', description: 'Путь к JSON-файлу конверта v2.')]
  #[CLI\Option(name: 'dry-run', description: 'Выполнить только валидацию и preview без записи в БД.')]
  #[CLI\Option(name: 'force', description: 'Игнорировать проверку duplicate_batch и unchanged.')]
  #[CLI\Option(name: 'allow-stale', description: 'Разрешить запись более старого пакета (игнорировать 409).')]
  public function importTestV2(
    string $stream,
    string $file,
    array $options = ['dry-run' => FALSE, 'force' => FALSE, 'allow-stale' => FALSE],
  ): int {
    if (!is_file($file)) {
      $this->io()->error('Файл не найден: ' . $file);
      return self::EXIT_FAILURE;
    }

    $raw = file_get_contents($file);
    if ($raw === FALSE) {
      $this->io()->error('Не удалось прочитать файл: ' . $file);
      return self::EXIT_FAILURE;
    }

    $envelope = $this->dataHelper->decodeJson($raw);
    $res = $this->ingestV2->ingest($stream, $envelope, [
      'dry_run' => !empty($options['dry-run']),
      'force' => !empty($options['force']),
      'allow_stale' => !empty($options['allow-stale']),
    ]);

    $this->io()->writeln(json_encode($res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    $http = (int) ($res['http_status'] ?? 200);
    return $http >= 400 ? self::EXIT_FAILURE : self::EXIT_SUCCESS;
  }

  /**
   * Удаляет архивы success/ и fail/ старше заданного числа дней.
   */
  #[CLI\Command(name: 'puls:import-prune', aliases: ['pimp-prune'])]
  #[CLI\Option(name: 'days', description: 'Срок хранения в днях (по умолчанию из настроек).')]
  public function importPrune(array $options = ['days' => 0]): int {
    $days = (int) ($options['days'] ?? 0);
    $res = $this->pipeline->pruneArchives($days > 0 ? $days : NULL);
    $this->io()->success(sprintf(
      'Архивы старше %d дн. очищены: удалено файлов — %d, пустых папок — %d.',
      $res['retention_days'],
      $res['deleted_files'],
      $res['removed_dirs']
    ));
    return self::EXIT_SUCCESS;
  }

}
