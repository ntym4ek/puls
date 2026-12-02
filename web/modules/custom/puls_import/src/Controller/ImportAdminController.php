<?php

declare(strict_types=1);

namespace Drupal\puls_import\Controller;

use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Url;
use Drupal\puls_import\Form\ImportSettingsForm;
use Drupal\puls_import\Form\ImportUploadForm;
use Drupal\puls_import\Service\ImportPipelineService;
use Drupal\puls_import\Service\ImportSlaService;
use Drupal\puls_import\Service\ImportStreamRegistry;
use Drupal\puls_import\Service\V2\CanonicalStreamRegistry;
use Drupal\puls_import\Service\V2\IngestAuthService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Контроллер страницы мониторинга и ручного управления импортом из 1С (v1 + API v2).
 */
final class ImportAdminController extends ControllerBase {

  public function __construct(
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $importConfigFactory,
    private readonly FormBuilderInterface $importFormBuilder,
    private readonly CsrfTokenGenerator $csrfToken,
    private readonly ImportPipelineService $pipeline,
    private readonly ImportStreamRegistry $streamRegistry,
    private readonly CanonicalStreamRegistry $v2Registry,
    private readonly ImportSlaService $slaService,
    private readonly IngestAuthService $authService,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('database'),
      $container->get('config.factory'),
      $container->get('form_builder'),
      $container->get('csrf_token'),
      $container->get('puls_import.pipeline'),
      $container->get('puls_import.stream_registry'),
      $container->get('puls_import.v2_registry'),
      $container->get('puls_import.sla_service'),
      $container->get('puls_import.ingest_auth'),
    );
  }

  /**
   * Отображает панель 1С-импорта, формы настроек/загрузки, карантин, SLA v2 и журнал операций.
   *
   * @return array<string, mixed>
   */
  public function overview(Request $request): array {
    $this->pipeline->ensureDirectories();
    $config = $this->importConfigFactory->get('puls_import.settings');

    $weekAgo = time() - 7 * 86400;
    $success7d = (int) $this->database->select('puls_import_log', 'l')
      ->condition('status', ['success', 'unchanged'], 'IN')
      ->condition('created_at', $weekAgo, '>=')
      ->countQuery()
      ->execute()
      ->fetchField();
    $fail7d = (int) $this->database->select('puls_import_log', 'l')
      ->condition('status', ['fail', 'stale_rejected'], 'IN')
      ->condition('created_at', $weekAgo, '>=')
      ->countQuery()
      ->execute()
      ->fetchField();

    $slaSummary = $this->slaService->getSummaryCounts();

    $filterStatus = trim((string) $request->query->get('status', ''));
    $filterStream = trim((string) $request->query->get('stream', ''));
    $filterProtocol = trim((string) $request->query->get('protocol', ''));

    $logQuery = $this->database->select('puls_import_log', 'l')
      ->fields('l')
      ->orderBy('id', 'DESC')
      ->range(0, 100);
    if ($filterStatus !== '' && in_array($filterStatus, ['success', 'unchanged', 'fail', 'stale_rejected'], TRUE)) {
      $logQuery->condition('status', $filterStatus);
    }
    if ($filterStream !== '') {
      $logQuery->condition('stream_id', $filterStream);
    }
    if ($filterProtocol !== '' && in_array($filterProtocol, ['v1', 'v2'], TRUE) && $this->database->schema()->fieldExists('puls_import_log', 'protocol_version')) {
      $logQuery->condition('protocol_version', $filterProtocol);
    }

    $logs = [];
    foreach ($logQuery->execute()->fetchAll() as $row) {
      $protocol = (string) ($row->protocol_version ?? 'v1');
      $archivePath = (string) ($row->archive_path ?? '');
      $canReplay = $protocol === 'v1' && $archivePath !== '';
      $replayUrl = $canReplay ? Url::fromRoute('puls_import.replay', ['log_id' => (int) $row->id]) : NULL;

      $logs[] = [
        'id' => (int) $row->id,
        'time' => date('d.m.Y H:i:s', (int) $row->created_at),
        'protocol' => $protocol,
        'stream_id' => (string) $row->stream_id,
        'queue_group' => (string) $row->queue_group,
        'batch_id' => (string) ($row->batch_id ?? ''),
        'filename' => (string) $row->filename,
        'status' => (string) $row->status,
        'records' => (int) $row->records_processed,
        'quarantined' => (int) ($row->quarantined_count ?? 0),
        'duration_ms' => (int) $row->duration_ms,
        'message' => (string) ($row->message ?? ''),
        'diff_summary' => (string) ($row->diff_summary ?? ''),
        'archive_path' => $archivePath,
        'can_replay' => $canReplay,
        'replay_url' => $replayUrl ? $replayUrl->toString() : '',
        'replay_token' => $replayUrl ? $this->csrfToken->get($replayUrl->getInternalPath()) : '',
      ];
    }

    // Загрузка открытых записей карантина.
    $quarantineRows = [];
    if ($this->database->schema()->tableExists('puls_import_quarantine')) {
      $qRows = $this->database->select('puls_import_quarantine', 'q')
        ->fields('q')
        ->condition('status', 'open')
        ->orderBy('id', 'DESC')
        ->range(0, 50)
        ->execute()
        ->fetchAll();

      foreach ($qRows as $q) {
        $resUrl = Url::fromRoute('puls_import.quarantine_action', ['id' => (int) $q->id, 'action' => 'resolve']);
        $ignUrl = Url::fromRoute('puls_import.quarantine_action', ['id' => (int) $q->id, 'action' => 'ignore']);
        $quarantineRows[] = [
          'id' => (int) $q->id,
          'time' => date('d.m.Y H:i', (int) $q->created_at),
          'stream_id' => (string) $q->stream_id,
          'batch_id' => (string) $q->batch_id,
          'row_index' => (int) $q->row_index,
          'reason_code' => (string) $q->reason_code,
          'reason_message' => (string) $q->reason_message,
          'row_json' => (string) ($q->row_json ?? ''),
          'resolve_url' => $resUrl->toString(),
          'resolve_token' => $this->csrfToken->get($resUrl->getInternalPath()),
          'ignore_url' => $ignUrl->toString(),
          'ignore_token' => $this->csrfToken->get($ignUrl->getInternalPath()),
        ];
      }
    }

    $runUrl = Url::fromRoute('puls_import.run_now');
    $pruneUrl = Url::fromRoute('puls_import.prune');
    $allStreams = [];
    foreach ($this->v2Registry->getStreams() as $s) {
      $allStreams[$s['id']] = ['id' => $s['id'], 'title' => '[v2] ' . $s['title']];
    }
    foreach ($this->streamRegistry->getStreams() as $s) {
      $allStreams[$s['id']] = ['id' => $s['id'], 'title' => '[v1] ' . $s['title']];
    }

    return [
      '#theme' => 'puls_import_admin',
      '#stats' => [
        'enabled' => (bool) $config->get('enabled'),
        'pending' => $this->pipeline->countPendingFiles(),
        'success_7d' => $success7d,
        'fail_7d' => $fail7d,
        'exchange_uri' => (string) ($config->get('exchange_uri') ?: 'private://exchange'),
        'api_v2_enabled' => (bool) ($config->get('api_v2_enabled') ?? TRUE),
        'secret_configured' => $this->authService->resolveSecret() !== '',
        'open_quarantine' => $slaSummary['open_quarantine_total'],
        'sla_overdue' => $slaSummary['overdue'],
      ],
      '#settings_form' => $this->importFormBuilder->getForm(ImportSettingsForm::class),
      '#upload_form' => $this->importFormBuilder->getForm(ImportUploadForm::class),
      '#run_url' => $runUrl->toString(),
      '#run_csrf_token' => $this->csrfToken->get($runUrl->getInternalPath()),
      '#prune_url' => $pruneUrl->toString(),
      '#prune_csrf_token' => $this->csrfToken->get($pruneUrl->getInternalPath()),
      '#api_info' => [
        'base_url' => $request->getSchemeAndHttpHost(),
        'health_url' => '/api/v2/health',
        'schemas_url' => '/api/v2/schemas',
        'ingest_template' => '/api/v2/ingest/{stream}',
      ],
      '#sla_rows' => $this->slaService->getSlaReport(),
      '#quarantine_rows' => $quarantineRows,
      '#streams' => $this->streamRegistry->getStreams(),
      '#logs' => $logs,
      '#filter_status' => $filterStatus,
      '#filter_stream' => $filterStream,
      '#filter_protocol' => $filterProtocol,
      '#attached' => [
        'drupalSettings' => [
          'pulsImportStreamsFilter' => array_values($allStreams),
        ],
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Запускает цикл обработки каталога обмена v1 по кнопке из админки.
   */
  public function runNow(): RedirectResponse {
    $res = $this->pipeline->run();
    if (!empty($res['locked'])) {
      $this->messenger()->addWarning('Конвейер уже выполняется другим процессом. Попробуйте через минуту.');
    }
    else {
      $this->messenger()->addStatus(sprintf(
        'Конвейер выполнен: найдено %d, обработано %d (успешно: %d, ошибок: %d, восстановлено зависших: %d) за %s сек.',
        $res['scanned'],
        $res['processed'],
        $res['success'],
        $res['failed'],
        $res['recovered'] ?? 0,
        $res['elapsed_sec']
      ));
    }

    return new RedirectResponse(Url::fromRoute('puls_import.admin')->toString());
  }

  /**
   * Повторно запускает импорт архивного файла по записи журнала.
   */
  public function replay(int $log_id): RedirectResponse {
    $res = $this->pipeline->replayLogEntry($log_id);
    if ($res['status'] === 'success') {
      $this->messenger()->addStatus(sprintf('Повторный импорт записи #%d (%s) выполнен: %s', $log_id, $res['filename'], $res['message']));
    }
    else {
      $this->messenger()->addError(sprintf('Ошибка повторного импорта записи #%d: %s', $log_id, $res['message']));
    }

    return new RedirectResponse(Url::fromRoute('puls_import.admin')->toString());
  }

  /**
   * Обновляет статус строки карантина (resolve / ignore).
   */
  public function quarantineAction(int $id, string $action): RedirectResponse {
    $newStatus = $action === 'resolve' ? 'resolved' : 'ignored';
    $updated = (int) $this->database->update('puls_import_quarantine')
      ->fields(['status' => $newStatus])
      ->condition('id', $id)
      ->execute();

    if ($updated > 0) {
      $this->messenger()->addStatus(sprintf('Запись карантина #%d переведена в статус "%s".', $id, $newStatus));
    }
    else {
      $this->messenger()->addWarning(sprintf('Запись карантина #%d не найдена.', $id));
    }

    return new RedirectResponse(Url::fromRoute('puls_import.admin')->toString());
  }

  /**
   * Очищает устаревшие архивы success/ и fail/.
   */
  public function pruneArchives(): RedirectResponse {
    $res = $this->pipeline->pruneArchives();
    $this->messenger()->addStatus(sprintf(
      'Очистка архивов (>%d дн.): удалено файлов — %d, пустых каталогов — %d.',
      $res['retention_days'],
      $res['deleted_files'],
      $res['removed_dirs']
    ));

    return new RedirectResponse(Url::fromRoute('puls_import.admin')->toString());
  }

}
