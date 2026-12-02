<?php

declare(strict_types=1);

namespace Drupal\puls_import\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\puls_import\Service\ImportDataHelper;
use Drupal\puls_import\Service\ImportSlaService;
use Drupal\puls_import\Service\V2\CanonicalStreamRegistry;
use Drupal\puls_import\Service\V2\IngestAuthService;
use Drupal\puls_import\Service\V2\IngestV2Service;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

//<editor-fold defaultstate="collapsed" desc="Описание: HTTP Push API v2 контроллер для интеграции с 1С">
// Назначение: принимает JSON/gzip пакеты из 1С по POST /api/v2/ingest/{stream}, отдаёт JSON Schema
// контрактов (/api/v2/schemas, /api/v2/schemas/{stream}), статус пакета (/api/v2/status/{batch_id})
// и эндпоинт диагностики связи (/api/v2/health).
//</editor-fold>

/**
 * Контроллер HTTP Push API v2 для приёма выгрузок 1С.
 */
final class IngestApiController extends ControllerBase {

  public function __construct(
    private readonly IngestAuthService $authService,
    private readonly IngestV2Service $ingestService,
    private readonly CanonicalStreamRegistry $registry,
    private readonly ImportDataHelper $dataHelper,
    private readonly ImportSlaService $slaService,
    private readonly Connection $database,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_import.ingest_auth'),
      $container->get('puls_import.v2_service'),
      $container->get('puls_import.v2_registry'),
      $container->get('puls_import.data_helper'),
      $container->get('puls_import.sla_service'),
      $container->get('database'),
    );
  }

  /**
   * POST /api/v2/ingest/{stream} — приём пакета данных в формате конверта v2.
   */
  public function ingest(string $stream, Request $request): JsonResponse {
    try {
      $rawBody = $this->authService->decodeRequestBody($request);
    }
    catch (\Throwable $e) {
      return new JsonResponse([
        'status' => 'error',
        'message' => $e->getMessage(),
      ], 400);
    }

    $auth = $this->authService->authenticate($request, $rawBody);
    if (!$auth['ok']) {
      return new JsonResponse([
        'status' => 'unauthorized',
        'message' => $auth['error'],
      ], $auth['status']);
    }

    try {
      $envelope = $this->dataHelper->decodeJson($rawBody);
    }
    catch (\Throwable $e) {
      return new JsonResponse([
        'status' => 'invalid_json',
        'message' => 'Некорректный JSON в теле запроса: ' . $e->getMessage(),
      ], 400);
    }

    $options = [
      'dry_run' => $request->query->getBoolean('dry_run', FALSE),
      'force' => $request->query->getBoolean('force', FALSE),
      'allow_stale' => $request->query->getBoolean('allow_stale', FALSE),
    ];

    $result = $this->ingestService->ingest($stream, $envelope, $options);
    $httpStatus = (int) ($result['http_status'] ?? 200);
    unset($result['http_status']);

    return new JsonResponse($result, $httpStatus);
  }

  /**
   * GET /api/v2/health — проверка доступности, аутентификации и SLA-сводки.
   */
  public function health(Request $request): JsonResponse {
    $auth = $this->authService->authenticate($request, '');
    if (!$auth['ok']) {
      return new JsonResponse([
        'status' => 'unauthorized',
        'message' => $auth['error'],
      ], $auth['status']);
    }

    return new JsonResponse([
      'status' => 'ok',
      'schema_version' => '2.0',
      'auth_method' => $auth['method'],
      'server_time_utc' => gmdate('Y-m-d\TH:i:s\Z'),
      'streams_count' => count($this->registry->getStreams()),
      'sla' => $this->slaService->getSummaryCounts(),
    ]);
  }

  /**
   * GET /api/v2/schemas — каталог всех 16 канонических потоков v2.
   */
  public function listSchemas(Request $request): JsonResponse {
    if (!$this->hasApiOrAdminAccess($request)) {
      return new JsonResponse(['status' => 'unauthorized', 'message' => 'Требуется авторизация API v2 или права администратора.'], 401);
    }

    $items = [];
    foreach ($this->registry->getStreams() as $stream) {
      $items[] = [
        'id' => $stream['id'],
        'title' => $stream['title'],
        'category' => $stream['category'],
        'sla_hours' => $stream['sla_hours'],
        'requires_company' => $stream['requires_company'],
        'allowed_modes' => $stream['allowed_modes'],
        'legacy_streams' => $stream['legacy_streams'],
        'ingest_url' => '/api/v2/ingest/' . $stream['id'],
        'schema_url' => '/api/v2/schemas/' . $stream['id'],
      ];
    }

    return new JsonResponse([
      'schema_version' => '2.0',
      'count' => count($items),
      'streams' => $items,
    ]);
  }

  /**
   * GET /api/v2/schemas/{stream} — JSON Schema (Draft 2020-12) для конкретного потока.
   */
  public function getSchema(string $stream, Request $request): JsonResponse {
    if (!$this->hasApiOrAdminAccess($request)) {
      return new JsonResponse(['status' => 'unauthorized', 'message' => 'Требуется авторизация API v2 или права администратора.'], 401);
    }

    $schema = $this->registry->buildJsonSchema($stream);
    if ($schema === NULL) {
      return new JsonResponse(['status' => 'not_found', 'message' => 'Поток не найден: ' . $stream], 404);
    }

    return new JsonResponse($schema);
  }

  /**
   * GET /api/v2/status/{batch_id} — статус обработки ранее отправленного пакета.
   */
  public function batchStatus(string $batch_id, Request $request): JsonResponse {
    if (!$this->hasApiOrAdminAccess($request)) {
      return new JsonResponse(['status' => 'unauthorized', 'message' => 'Требуется авторизация API v2 или права администратора.'], 401);
    }

    $row = $this->database->select('puls_import_log', 'l')
      ->fields('l')
      ->condition('batch_id', trim($batch_id))
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchObject();

    if (!$row) {
      return new JsonResponse([
        'status' => 'not_found',
        'batch_id' => $batch_id,
        'message' => 'Пакет с таким batch_id не найден в журнале.',
      ], 404);
    }

    $quarantine = $this->database->select('puls_import_quarantine', 'q')
      ->fields('q', ['id', 'row_index', 'reason_code', 'reason_message', 'status'])
      ->condition('batch_id', trim($batch_id))
      ->orderBy('row_index', 'ASC')
      ->range(0, 100)
      ->execute()
      ->fetchAll();

    return new JsonResponse([
      'batch_id' => (string) $row->batch_id,
      'stream' => (string) $row->stream_id,
      'protocol_version' => (string) ($row->protocol_version ?? 'v1'),
      'status' => (string) $row->status,
      'scope_key' => (string) ($row->scope_key ?? ''),
      'records_processed' => (int) $row->records_processed,
      'quarantined_count' => (int) ($row->quarantined_count ?? 0),
      'duration_ms' => (int) $row->duration_ms,
      'message' => (string) ($row->message ?? ''),
      'diff_summary' => (string) ($row->diff_summary ?? ''),
      'created_at_utc' => gmdate('Y-m-d\TH:i:s\Z', (int) $row->created_at),
      'quarantine' => $quarantine,
    ]);
  }

  /**
   * Разрешает доступ к метаданным API либо по сессии администратора, либо по ключу API v2.
   */
  private function hasApiOrAdminAccess(Request $request): bool {
    if ($this->currentUser()->hasPermission('administer puls import')) {
      return TRUE;
    }
    $auth = $this->authService->authenticate($request, '');
    return $auth['ok'];
  }

}
