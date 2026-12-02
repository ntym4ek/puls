<?php

declare(strict_types=1);

namespace Drupal\puls_core\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_core\Registry\SectionRegistry;
use Drupal\puls_core\Service\PulsContextService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

//<editor-fold defaultstate="collapsed" desc="Описание: контроллер стартовой страницы и секций /d/{section}">
// Назначение: направляет авторизованного пользователя на первый доступный раздел (/dashboard)
// и формирует каркасную страницу секции /d/{section} с переключателем доступных предприятий
// и перечнем открытых пользователю виджетов.
//</editor-fold>

/**
 * Контроллер разделов аналитического портала Puls.
 */
final class DashboardController extends ControllerBase {

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly SectionRegistry $sectionRegistry,
    private readonly PulsContextService $contextService,
    private readonly \Drupal\puls_core\Section\SectionBuilderManager $sectionBuilderManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_core.access_manager'),
      $container->get('puls_core.section_registry'),
      $container->get('puls_core.context_service'),
      $container->get('puls_core.section_builder_manager'),
    );
  }

  /**
   * Стартовый маршрут /dashboard: открывает Сводку или первый доступный раздел.
   */
  public function front(): RedirectResponse|array {
    $account = $this->currentUser();
    $allowed = $this->accessManager->getAllowedSections($account);
    if ($allowed === []) {
      if (\Drupal::moduleHandler()->moduleExists('puls_tracker') && \Drupal::hasService('puls_tracker.access_check')) {
        /** @var \Drupal\puls_tracker\Access\TrackerAccessCheck $tracker_access */
        $tracker_access = \Drupal::service('puls_tracker.access_check');
        if ($tracker_access->canManage($account)) {
          return new RedirectResponse('/admin/puls/tracker');
        }
      }

      return [
        '#type' => 'component',
        '#component' => 'base11:empty-state',
        '#props' => [
          'title' => 'Доступ к отчётам ещё не настроен',
          'description' => 'Администратор портала должен выдать вам доступ к предприятиям и виджетам в разделе управления доступом.',
          'heading_level' => 'h1',
          'variant' => 'card',
          'full_height' => TRUE,
        ],
      ];
    }

    $target = isset($allowed['overview']) ? 'overview' : array_key_first($allowed);
    $url = Url::fromRoute('puls_core.section', ['section' => $target])->toString();
    return new RedirectResponse($url);
  }

  /**
   * Проверка доступа к маршруту /d/{section} по строгому белому списку.
   */
  public function accessSection(string $section, AccountInterface $account): AccessResultInterface {
    if ($this->sectionRegistry->get($section) === NULL) {
      return AccessResult::forbidden('Неизвестная секция.')->cachePerUser();
    }
    return AccessResult::allowedIf($this->accessManager->canAccessSection($account, $section))
      ->cachePerUser();
  }

  /**
   * Динамический заголовок секции.
   */
  public function sectionTitle(string $section): string {
    $def = $this->sectionRegistry->get($section);
    return $def ? (string) $def['title'] : 'Раздел отчётности';
  }

  /**
   * Вывод содержимого раздела дашборда /d/{section}.
   */
  public function section(string $section): array|RedirectResponse {
    $section_def = $this->sectionRegistry->get($section);
    $company = $this->contextService->getActiveCompany();
    $allowed_companies = $this->accessManager->getAllowedCompanies($this->currentUser());
    $period = $this->contextService->getActivePeriod($company);

    $widgets = $this->accessManager->getAllowedWidgetsForSection(
      $this->currentUser(),
      $section,
      $company?->code,
    );

    if ($widgets === []) {
      if ($company !== NULL) {
        $available_sections = $this->accessManager->getAllowedSections($this->currentUser(), (string) $company->code);
        if ($available_sections !== []) {
          $target_section = isset($available_sections['overview']) ? 'overview' : (string) array_key_first($available_sections);
          if ($target_section !== $section) {
            return new RedirectResponse(Url::fromRoute('puls_core.section', ['section' => $target_section], [
              'query' => [
                'company' => (string) $company->code,
                'month' => (int) $period['month'],
                'year' => (int) $period['year'],
              ],
            ])->toString());
          }
        }
      }
      return [
        '#cache' => [
          'contexts' => ['user', 'url.query_args', 'session'],
          'max-age' => 0,
        ],
        'empty' => [
          '#type' => 'component',
          '#component' => 'base11:empty-state',
          '#props' => [
            'title' => 'Нет виджетов для выбранного предприятия',
            'description' => 'В разделе «' . ($section_def['title'] ?? $section) . '» нет графиков, относящихся к контексту «' . ($company->short_name ?? '') . '» или разрешённых вашей учётной записи.',
            'heading_level' => 'h2',
            'variant' => 'card',
          ],
        ],
      ];
    }

    if ($builder = $this->sectionBuilderManager->getBuilder($section)) {
      $builder_context = [
        'section' => $section_def,
        'company' => $company,
        'allowed_companies' => $allowed_companies,
        'period' => $period,
        'widgets' => $widgets,
        'account' => $this->currentUser(),
      ];
      $build = $builder->build($builder_context);
      \Drupal::moduleHandler()->alter('puls_section_build', $build, $builder_context);
      $build['#cache'] = [
        'contexts' => ['user', 'url.query_args', 'session'],
        'max-age' => 0,
      ];
      return $build;
    }

    $build = [
      '#cache' => [
        'contexts' => ['user', 'url.query_args', 'session'],
        'max-age' => 0,
      ],
      'grid' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['grid', 'grid--2']],
      ],
    ];
    foreach ($widgets as $widget_id => $widget) {
      $build['grid'][$widget_id] = [
        '#type' => 'component',
        '#component' => 'base11:card',
        '#props' => ['variant' => 'default'],
        '#slots' => [
          'header' => [
            '#markup' => '<h3>' . htmlspecialchars($widget['title'], ENT_QUOTES, 'UTF-8') . '</h3>',
          ],
          'body' => [
            '#markup' => '<p class="text-muted">ID виджета: <code>' . htmlspecialchars($widget_id, ENT_QUOTES, 'UTF-8')
              . '</code> • Архетип: <code>' . htmlspecialchars($widget['archetype'], ENT_QUOTES, 'UTF-8')
              . '</code> (визуализация подключается на следующем этапе).</p>',
          ],
        ],
      ];
    }

    return $build;
  }

}
