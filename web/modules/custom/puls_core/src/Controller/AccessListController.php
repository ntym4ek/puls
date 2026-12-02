<?php

declare(strict_types=1);

namespace Drupal\puls_core\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\user\Entity\User;
use Symfony\Component\DependencyInjection\ContainerInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: обзорная таблица прав доступа сотрудников">
// Назначение: выводит список всех пользователей портала, их системную роль и сводку
// открытых предприятий/виджетов со ссылками на редактирование матрицы доступа.
//</editor-fold>

/**
 * Контроллер списка пользователей и их прав доступа в портале Puls.
 */
final class AccessListController extends ControllerBase {

  public function __construct(
    private readonly PulsAccessManager $accessManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_core.access_manager'),
    );
  }

  /**
   * Страница списка пользователей и их прав доступа (/admin/puls/access).
   */
  public function overview(): array {
    $uids = $this->entityTypeManager()->getStorage('user')->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', 0, '>')
      ->sort('status', 'DESC')
      ->sort('name', 'ASC')
      ->execute();

    /** @var \Drupal\user\UserInterface[] $users */
    $users = User::loadMultiple($uids);

    $rows = [];
    foreach ($users as $account) {
      $is_admin = $this->accessManager->isAdmin($account);
      $companies = $this->accessManager->getAllowedCompanies($account);
      $widgets = $this->accessManager->getAllowedWidgetIds($account);

      $role_label = 'Сотрудник (просмотр)';
      if ($is_admin) {
        $role_label = 'Администратор (полный доступ)';
      }
      elseif ($account->hasRole('analyst')) {
        $role_label = 'Аналитик / Редактор';
      }

      $company_names = $is_admin
        ? 'Все предприятия'
        : ($companies ? implode(', ', array_map(static fn(object $c): string => $c->short_name, $companies)) : '— нет —');

      $widgets_summary = $is_admin ? 'Все виджеты' : (string) count($widgets);

      $rows[] = [
        'name' => $account->getDisplayName() . ($account->isBlocked() ? ' (заблокирован)' : ''),
        'mail' => $account->getEmail() ?: '—',
        'role' => $role_label,
        'companies' => $company_names,
        'widgets' => $widgets_summary,
        'actions' => [
          'data' => [
            '#type' => 'link',
            '#title' => 'Настроить доступ',
            '#url' => Url::fromRoute('puls_core.user_access', ['user' => $account->id()]),
            '#attributes' => ['class' => ['button', 'button--small']],
          ],
        ],
      ];
    }

    return [
      'intro' => [
        '#markup' => '<p>Действует строгий белый список: не-администраторам закрыто всё, кроме явно отмеченных компаний и графиков. Для массовой выдачи доступа ко всем пользователям используйте вкладку «Выдать доступ по виджету/компании».</p>',
      ],
      'table' => [
        '#type' => 'table',
        '#header' => ['Сотрудник', 'E-Mail', 'Системная роль', 'Разрешённые предприятия', 'Виджетов', 'Действия'],
        '#rows' => $rows,
        '#empty' => 'Пользователи не найдены.',
      ],
    ];
  }

}
