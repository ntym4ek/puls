<?php

declare(strict_types=1);

namespace Drupal\puls_lineage\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_core\Registry\WidgetRegistry;
use Drupal\puls_core\Service\PulsContextService;
use Drupal\puls_lineage\Service\WidgetLineageInspector;
use Drupal\puls_storage\Repository\CompanyRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

//<editor-fold defaultstate="collapsed" desc="Описание: JSON API контроллер инспекции источников данных виджета">
// Назначение: принимает AJAX-запрос от кнопки администратора в карточке виджета или KPI-полосе,
// проверяет принадлежность к администраторам через PulsAccessManager::isAdmin(),
// резолвит компанию/период и возвращает полную диагностику Data Lineage в формате JSON.
//</editor-fold>

/**
 * Контроллер API инспектора источников данных (только для администраторов).
 */
final class LineageApiController extends ControllerBase {

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly WidgetRegistry $widgetRegistry,
    private readonly CompanyRepository $companyRepository,
    private readonly PulsContextService $contextService,
    private readonly WidgetLineageInspector $inspector,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_core.access_manager'),
      $container->get('puls_core.widget_registry'),
      $container->get('puls_storage.company_repository'),
      $container->get('puls_core.context_service'),
      $container->get('puls_lineage.inspector'),
    );
  }

  /**
   * Разрешает доступ строго администраторам и только для существующих виджетов.
   */
  public function access(string $widget_id, AccountInterface $account): AccessResultInterface {
    $allowed = $this->accessManager->isAdmin($account)
      && $this->widgetRegistry->get($widget_id) !== NULL;
    return AccessResult::allowedIf($allowed)->cachePerUser();
  }

  /**
   * Выполняет трассировку виджета и возвращает JSON-отчёт Data Lineage (GET).
   */
  public function inspect(string $widget_id, Request $request): JsonResponse {
    $company = $this->resolveCompany($request);
    if ($company === NULL) {
      return new JsonResponse([
        'status' => 'error',
        'message' => 'Не удалось определить предприятие для диагностики.',
      ], 400);
    }

    $period = $this->contextService->getActivePeriod($company);

    try {
      $lineage = $this->inspector->inspect($widget_id, $company, $period);
      return new JsonResponse([
        'status' => 'ok',
        'lineage' => $lineage,
      ]);
    }
    catch (\Throwable $e) {
      return new JsonResponse([
        'status' => 'error',
        'message' => 'Ошибка сбора трассировки: ' . $e->getMessage(),
      ], 500);
    }
  }

  /**
   * Определяет предприятие по параметру company (ID или код) либо из активного контекста.
   */
  private function resolveCompany(Request $request): ?object {
    $raw = trim((string) $request->query->get('company', ''));
    if ($raw !== '') {
      if (ctype_digit($raw) && (int) $raw > 0) {
        $by_id = $this->companyRepository->getById((int) $raw);
        if ($by_id !== NULL) {
          return $by_id;
        }
      }
      $by_code = $this->companyRepository->getByCode($raw);
      if ($by_code !== NULL) {
        return $by_code;
      }
    }

    return $this->contextService->getActiveCompany();
  }

}
