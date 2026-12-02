<?php

declare(strict_types=1);

namespace Drupal\puls_tracker\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\user\UserDataInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Контроль доступа к управлению QR/URL-трекером.
 *
 * Разрешает вход администраторам, обладателям права «manage puls tracker»
 * и пользователям с исторической ролью «dep_2a user».
 */
final class TrackerAccessCheck implements ContainerInjectionInterface {

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly UserDataInterface $userData,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_core.access_manager'),
      $container->get('user.data'),
    );
  }

  /**
   * Проверяет права текущего пользователя на управление трекером.
   */
  public function access(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($this->canManage($account))->cachePerUser();
  }

  /**
   * Возвращает TRUE, если пользователь может работать с разделом трекера.
   */
  public function canManage(AccountInterface $account): bool {
    if ($account->isAnonymous()) {
      return FALSE;
    }
    if ($this->accessManager->isAdmin($account) || $account->hasPermission('manage puls tracker')) {
      return TRUE;
    }
    $legacyRoles = $this->userData->get('puls_core', (int) $account->id(), 'legacy_d7_roles');
    return is_array($legacyRoles) && in_array('dep_2a user', $legacyRoles, TRUE);
  }

}
