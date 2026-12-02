<?php

declare(strict_types=1);

namespace Drupal\project\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Url;

/**
 * Хуки дочерней темы оформления «Пульс» (project).
 */
class ProjectHooks {

  /**
   * Карта иконок Base11 для разделов бокового меню (резерв, если icon не задан в SectionRegistry).
   */
  private const SECTION_ICONS = [
    'overview' => 'bar-chart',
    'investments' => 'arrow-up',
    'sales' => 'cart',
    'debt' => 'warning',
    'finance' => 'bar-chart',
    'bank' => 'inbox',
    'production' => 'refresh',
    'inventory' => 'inbox',
    'procurement' => 'external-link',
    'registrations' => 'check',
    'hr' => 'user',
  ];

  /**
   * Реализует hook_preprocess_HOOK() для шаблона page.html.twig.
   */
  #[Hook('preprocess_page')]
  public function preprocessPage(array &$variables): void {
    $route_match = \Drupal::routeMatch();
    $route_name = (string) $route_match->getRouteName();
    $account = \Drupal::currentUser();

    $auth_routes = [
      'user.login',
      'user.pass',
      'user.register',
      'user.reset',
      'user.reset.form',
      'user.reset.login',
    ];

    $is_kiosk = in_array($route_name, ['puls_operations.tv_pair', 'puls_operations.screen_view'], TRUE);
    $is_auth = $account->isAnonymous() || in_array($route_name, $auth_routes, TRUE);
    $variables['puls_layout_mode'] = $is_kiosk ? 'kiosk' : ($is_auth ? 'auth' : 'dashboard');
    $variables['puls_is_admin_route'] = \Drupal::service('router.admin_context')->isAdminRoute();

    if ($is_kiosk || $is_auth || !\Drupal::hasService('puls_core.access_manager') || !\Drupal::hasService('puls_core.context_service')) {
      return;
    }

    /** @var \Drupal\puls_core\Access\PulsAccessManager $access_manager */
    $access_manager = \Drupal::service('puls_core.access_manager');
    /** @var \Drupal\puls_core\Service\PulsContextService $context_service */
    $context_service = \Drupal::service('puls_core.context_service');

    $request = \Drupal::request();
    $active_section = $route_name === 'puls_core.section' ? (string) $route_match->getParameter('section') : '';
    $active_company = $context_service->getActiveCompany();
    $period = $context_service->getActivePeriod($active_company);
    $allowed_companies = $access_manager->getAllowedCompanies($account);

    $current_path = \Drupal::service('path.current')->getPath();
    if ($route_name === 'puls_core.section' && $active_section !== '') {
      $current_path = '/d/' . $active_section;
    }

    // Группы навигации бокового меню с иконками и состоянием активности.
    $active_code = $active_company ? (string) $active_company->code : NULL;
    $nav_data = $access_manager->getSidebarNavigation($account, $active_code);
    $nav_groups = [];
    $is_grouped = !empty($nav_data['grouped']);
    foreach ($nav_data['groups'] ?? [] as $group) {
      $items = [];
      foreach ($group['items'] ?? [] as $section_def) {
        $section_id = (string) ($section_def['id'] ?? '');
        if ($section_id === '') {
          continue;
        }
        $route_options = [];
        if ($active_code !== NULL) {
          $route_options['query'] = [
            'company' => $active_code,
            'month' => (int) $period['month'],
            'year' => (int) $period['year'],
          ];
        }
        $items[] = [
          'id' => $section_id,
          'title' => (string) ($section_def['title'] ?? $section_id),
          'url' => Url::fromRoute('puls_core.section', ['section' => $section_id], $route_options)->toString(),
          'icon' => (string) ($section_def['icon'] ?? self::SECTION_ICONS[$section_id] ?? 'bar-chart'),
          'is_active' => $active_section === $section_id,
        ];
      }
      if ($items !== []) {
        $nav_groups[] = [
          'id' => (string) ($group['id'] ?? ''),
          'title' => $is_grouped ? (string) ($group['label'] ?? '') : '',
          'items' => $items,
        ];
      }
    }

    // Список доступных предприятий для переключателя в шапке.
    $companies = [];
    foreach ($allowed_companies as $item) {
      $item_code = (string) $item->code;
      $query = [
        'company' => $item_code,
        'month' => (int) $period['month'],
        'year' => (int) $period['year'],
      ];
      $switch_url = Url::fromUserInput($current_path, ['query' => $query])->toString();
      if ($active_section !== '' && $access_manager->getAllowedWidgetsForSection($account, $active_section, $item_code) === []) {
        $candidate_sections = $access_manager->getAllowedSections($account, $item_code);
        if ($candidate_sections !== []) {
          $fallback_section = isset($candidate_sections['overview']) ? 'overview' : (string) array_key_first($candidate_sections);
          $switch_url = Url::fromRoute('puls_core.section', ['section' => $fallback_section], ['query' => $query])->toString();
        }
      }
      $companies[] = [
        'id' => (int) $item->id,
        'code' => $item_code,
        'short_name' => (string) $item->short_name,
        'name' => (string) $item->name,
        'is_active' => $active_company && $active_company->code === $item->code,
        'url' => $switch_url,
      ];
    }

    $is_admin = $access_manager->isAdmin($account);
    $roles = $account->getRoles();
    $role_label = 'Руководитель';
    if ($is_admin) {
      $role_label = 'Администратор';
    }
    elseif (in_array('analyst', $roles, TRUE)) {
      $role_label = 'Аналитик';
    }

    // Заголовок шапки с учётом активного раздела или каталога инфоэкранов.
    $section_title = NULL;
    if ($active_section !== '' && \Drupal::hasService('puls_core.section_registry')) {
      $sec_def = \Drupal::service('puls_core.section_registry')->get($active_section);
      $section_title = $sec_def['title'] ?? NULL;
    }
    elseif ($route_name === 'puls_operations.screens_hub') {
      $section_title = 'Инфоэкраны (ТВ)';
    }
    elseif (in_array($route_name, [
      'puls_core.dictionaries',
      'puls_core.dictionary_list',
      'puls_core.dictionary_add',
      'puls_core.dictionary_edit',
    ], TRUE)) {
      $section_title = 'Справочники портала';
    }

    $display_name = (string) $account->getDisplayName();
    $initials = mb_strtoupper(mb_substr(trim($display_name), 0, 2));

    $service_links = [];
    if (\Drupal::hasService('puls_operations.screen_registry')) {
      /** @var \Drupal\puls_operations\Screen\ScreenRegistry $screen_registry */
      $screen_registry = \Drupal::service('puls_operations.screen_registry');
      $allowed_screens = $screen_registry->getAllowedForAccount($account);
      $has_company_screen = $active_code !== NULL && $screen_registry->getByCompanyCode($active_code) !== [];
      if ($allowed_screens !== [] && ($is_admin || $has_company_screen || $route_name === 'puls_operations.screens_hub')) {
        $service_links[] = [
          'title' => 'Инфоэкраны (ТВ)',
          'url' => '/screens',
          'icon' => 'tv',
          'is_active' => $route_name === 'puls_operations.screens_hub',
        ];
      }
    }

    $admin_links = [];
    if ($is_admin) {
      $admin_links = [
        [
          'title' => 'Матрица доступа',
          'url' => Url::fromRoute('puls_core.access_overview')->toString(),
          'icon' => 'lock',
          'is_active' => $route_name === 'puls_core.access_overview',
        ],
        [
          'title' => 'Справочники',
          'url' => Url::fromRoute('puls_core.dictionaries')->toString(),
          'icon' => 'copy',
          'is_active' => in_array($route_name, [
            'puls_core.dictionaries',
            'puls_core.dictionary_list',
            'puls_core.dictionary_add',
            'puls_core.dictionary_edit',
          ], TRUE),
        ],
      ];
      if (\Drupal::moduleHandler()->moduleExists('puls_migrate_d7')) {
        $admin_links[] = [
          'title' => 'Миграция D7',
          'url' => '/admin/puls/migrate',
          'icon' => 'refresh',
          'is_active' => str_starts_with($route_name, 'puls_migrate_d7'),
        ];
      }
      if (\Drupal::moduleHandler()->moduleExists('puls_import')) {
        $admin_links[] = [
          'title' => 'Импорт 1С',
          'url' => '/admin/puls/import',
          'icon' => 'inbox',
          'is_active' => str_starts_with($route_name, 'puls_import'),
        ];
      }
    }

    if (\Drupal::moduleHandler()->moduleExists('puls_tracker') && \Drupal::hasService('puls_tracker.access_check')) {
      /** @var \Drupal\puls_tracker\Access\TrackerAccessCheck $tracker_access */
      $tracker_access = \Drupal::service('puls_tracker.access_check');
      if ($tracker_access->canManage($account)) {
        $admin_links[] = [
          'title' => 'QR-трекер',
          'url' => '/admin/puls/tracker',
          'icon' => 'external-link',
          'is_active' => str_starts_with($route_name, 'puls_tracker'),
        ];
      }
    }

    $variables['puls_shell'] = [
      'home_url' => Url::fromRoute('puls_core.front')->toString(),
      'user_name' => $display_name,
      'user_initials' => $initials !== '' ? $initials : 'U',
      'user_role_label' => $role_label,
      'is_admin' => $is_admin,
      'nav_groups' => $nav_groups,
      'service_links' => $service_links,
      'admin_links' => $admin_links,
      'logout_url' => Url::fromRoute('user.logout')->toString(),
      'profile_url' => Url::fromRoute('user.page')->toString(),
      'companies' => $companies,
      'active_company' => $active_company ? [
        'code' => (string) $active_company->code,
        'short_name' => (string) $active_company->short_name,
        'name' => (string) $active_company->name,
      ] : NULL,
      'period' => $period,
      'months' => $context_service->getMonthLabels(),
      'years' => $context_service->getAvailableYears(),
      'form_action' => $request->getPathInfo(),
      'section_title' => $section_title,
      'active_section' => $active_section,
      'favorites_count' => count($access_manager->getUserFavorites($account)),
    ];

    $variables['#cache']['contexts'][] = 'user';
    $variables['#cache']['contexts'][] = 'url.query_args';
    $variables['#cache']['contexts'][] = 'session';
  }

}
