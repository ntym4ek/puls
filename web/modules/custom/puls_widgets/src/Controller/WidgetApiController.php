<?php

declare(strict_types=1);

namespace Drupal\puls_widgets\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_widgets\Manual\ManualMetricGridService;
use Drupal\puls_widgets\Note\ReportNoteRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * JSON API для интерактивных действий с BI-виджетами (избранное, заметки, ввод Excel).
 */
final class WidgetApiController extends ControllerBase {

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly ReportNoteRepository $noteRepository,
    private readonly ManualMetricGridService $manualGridService,
    private readonly CsrfTokenGenerator $csrfToken,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_core.access_manager'),
      $container->get('puls_widgets.note_repository'),
      $container->get('puls_widgets.manual_grid'),
      $container->get('csrf_token'),
    );
  }

  /**
   * Проверяет право просмотра виджета (для избранного и чтения заметок).
   */
  public function accessWidgetView(string $widget_id, AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($this->accessManager->canAccessWidget($account, $widget_id))
      ->cachePerUser();
  }

  /**
   * Проверяет базовое право редактирования виджета (наличие роли/права на ввод).
   */
  public function accessWidgetEdit(string $widget_id, AccountInterface $account): AccessResultInterface {
    $allowed = $account->hasPermission('edit puls manual data')
      && $this->accessManager->canAccessWidget($account, $widget_id);
    return AccessResult::allowedIf($allowed)->cachePerUser();
  }

  /**
   * Переключает признак «Избранное» для текущего пользователя (POST).
   */
  public function toggleFavorite(string $widget_id, Request $request): JsonResponse {
    if (!$this->validateCsrf($request)) {
      return $this->jsonError('Недействительный токен безопасности (CSRF).', 403);
    }

    $is_favorite = $this->accessManager->toggleFavorite((int) $this->currentUser()->id(), $widget_id);
    return new JsonResponse([
      'status' => 'ok',
      'widget_id' => $widget_id,
      'is_favorite' => $is_favorite,
    ]);
  }

  /**
   * Возвращает текстовое примечание к виджету (GET).
   */
  public function getNote(string $widget_id, Request $request): JsonResponse {
    $company_id = (int) $request->query->get('company', 0);
    $period_date = (string) $request->query->get('period_date', '');
    if ($company_id <= 0 || !$this->isValidDate($period_date)) {
      return $this->jsonError('Некорректные параметры company или period_date.', 400);
    }
    if (!$this->accessManager->canAccessCompany($this->currentUser(), $company_id)) {
      return $this->jsonError('Нет доступа к указанному предприятию.', 403);
    }

    $note = $this->noteRepository->getNote($widget_id, $company_id, $period_date);
    return new JsonResponse([
      'status' => 'ok',
      'widget_id' => $widget_id,
      'company_id' => $company_id,
      'period_date' => $period_date,
      'summary_html' => $note ? $note->summary_html : '',
      'summary_text' => $note ? $note->summary_text : '',
      'author_name' => $note ? (string) ($note->author_name ?? '') : '',
      'updated_at' => $note ? date('d.m.Y H:i', (int) $note->updated_at) : '',
    ]);
  }

  /**
   * Сохраняет или очищает примечание к виджету (POST).
   */
  public function saveNote(string $widget_id, Request $request): JsonResponse {
    if (!$this->validateCsrf($request)) {
      return $this->jsonError('Недействительный токен безопасности (CSRF).', 403);
    }

    $payload = $this->decodeJson($request);
    $company_id = (int) ($payload['company_id'] ?? 0);
    $period_date = (string) ($payload['period_date'] ?? '');
    $text = (string) ($payload['text'] ?? '');

    if ($company_id <= 0 || !$this->isValidDate($period_date)) {
      return $this->jsonError('Некорректные параметры company_id или period_date.', 400);
    }
    if (!$this->accessManager->canAccessCompany($this->currentUser(), $company_id)) {
      return $this->jsonError('Нет доступа к указанному предприятию.', 403);
    }

    $note = $this->noteRepository->saveNote(
      $widget_id,
      $company_id,
      $period_date,
      $text,
      (int) $this->currentUser()->id(),
    );

    return new JsonResponse([
      'status' => 'ok',
      'widget_id' => $widget_id,
      'company_id' => $company_id,
      'period_date' => $period_date,
      'summary_html' => $note ? $note->summary_html : '',
      'summary_text' => $note ? $note->summary_text : '',
      'author_name' => $note ? (string) ($note->author_name ?? '') : '',
      'updated_at' => $note ? date('d.m.Y H:i', (int) $note->updated_at) : '',
    ]);
  }

  /**
   * Возвращает схему и текущие данные модального редактора ручного ввода (GET).
   */
  public function getManualGrid(string $widget_id, Request $request): JsonResponse {
    $company_id = (int) $request->query->get('company', 0);
    $year = (int) $request->query->get('year', date('Y'));
    $month = (int) $request->query->get('month', date('n'));

    if ($company_id <= 0) {
      return $this->jsonError('Не указано предприятие.', 400);
    }
    if (!$this->accessManager->canEditWidget($this->currentUser(), $widget_id, $company_id)) {
      return $this->jsonError('Нет прав на ручной ввод данных этого виджета.', 403);
    }

    $schema = $this->manualGridService->getGridSchema($widget_id, $company_id, $year, $month);
    if ($schema === NULL) {
      return $this->jsonError('Таблица ручного ввода не настроена для данного контекста.', 404);
    }

    return new JsonResponse([
      'status' => 'ok',
      'schema' => $schema,
    ]);
  }

  /**
   * Сохраняет данные из модальной таблицы ручного ввода (POST).
   */
  public function saveManualGrid(string $widget_id, Request $request): JsonResponse {
    if (!$this->validateCsrf($request)) {
      return $this->jsonError('Недействительный токен безопасности (CSRF).', 403);
    }

    $payload = $this->decodeJson($request);
    $company_id = (int) ($payload['company_id'] ?? 0);
    $year = (int) ($payload['year'] ?? date('Y'));
    $month = (int) ($payload['month'] ?? date('n'));
    $mode = (string) ($payload['mode'] ?? 'grid');

    if ($company_id <= 0) {
      return $this->jsonError('Не указано предприятие.', 400);
    }
    if (!$this->accessManager->canEditWidget($this->currentUser(), $widget_id, $company_id)) {
      return $this->jsonError('Нет прав на ручной ввод данных этого виджета.', 403);
    }

    if ($mode === 'sheet') {
      $result = $this->manualGridService->saveSheet(
        $widget_id,
        $company_id,
        $year,
        $month,
        $payload['sheet'] ?? NULL,
      );
      return new JsonResponse([
        'status' => 'ok',
        'updated' => $result['updated'],
        'deleted' => $result['deleted'],
      ]);
    }

    $cells = $payload['cells'] ?? [];
    if (!is_array($cells)) {
      return $this->jsonError('Некорректный формат данных таблицы.', 400);
    }

    $result = $this->manualGridService->saveGrid($widget_id, $company_id, $year, $month, $cells);

    // При явном сохранении по справочнику очищаем произвольную матрицу за этот период, чтобы она не перекрывала таблицу.
    $schema = $this->manualGridService->getGridSchema($widget_id, $company_id, $year, $month);
    if (!empty($schema['supports_sheet']) && !empty($schema['sheet_config'])) {
      $cfg = $schema['sheet_config'];
      $deleted_sheets = $this->manualGridService->deleteSheet(
        (string) ($cfg['metric_code'] ?? ''),
        $company_id,
        (string) ($cfg['period_date'] ?? ''),
        (string) ($cfg['record_type'] ?? ''),
      );
      $result['deleted'] += $deleted_sheets;
    }

    return new JsonResponse([
      'status' => 'ok',
      'updated' => $result['updated'],
      'deleted' => $result['deleted'],
    ]);
  }

  private function validateCsrf(Request $request): bool {
    $token = (string) $request->headers->get('X-CSRF-Token', '');
    return $token !== '' && $this->csrfToken->validate($token, 'puls_widgets');
  }

  private function decodeJson(Request $request): array {
    $decoded = json_decode($request->getContent() ?: '{}', TRUE);
    return is_array($decoded) ? $decoded : [];
  }

  private function isValidDate(string $date): bool {
    return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $date);
  }

  private function jsonError(string $message, int $status): JsonResponse {
    return new JsonResponse(['status' => 'error', 'message' => $message], $status);
  }

}
