<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\puls_operations\Form\ScreenDirectTokenForm;
use Drupal\puls_operations\Form\ScreenPairForm;
use Drupal\puls_operations\Screen\KioskTokenManager;
use Drupal\puls_operations\Screen\ScreenRegistry;
use Drupal\puls_storage\Repository\CompanyRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

//<editor-fold defaultstate="collapsed" desc="Описание: контроллер единого хаба управления инфоэкранами (/screens)">
// Назначение: отображает доступные пользователю ТВ-панели, формы привязки по PIN (/tv)
// и генерации прямых ссылок ?k=<token>, а также реестр подключённых устройств с отзывом в 1 клик.
//</editor-fold>

/**
 * Контроллер каталога и управления ТВ-инфоэкранами `/screens`.
 */
final class ScreensHubController extends ControllerBase {

  public function __construct(
    private readonly ScreenRegistry $screenRegistry,
    private readonly KioskTokenManager $tokenManager,
    private readonly CompanyRepository $companyRepository,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_operations.screen_registry'),
      $container->get('puls_operations.kiosk_token_manager'),
      $container->get('puls_storage.company_repository'),
    );
  }

  /**
   * Доступ к хабу /screens: только при наличии разрешённых инфоэкранов.
   */
  public function access(AccountInterface $account): AccessResultInterface {
    $allowed = $this->screenRegistry->getAllowedForAccount($account);
    return AccessResult::allowedIf($allowed !== [])->cachePerUser();
  }

  /**
   * Каталог инфоэкранов и управление токенами (/screens).
   */
  public function overview(Request $request): array {
    $allowed_screens = $this->screenRegistry->getAllowedForAccount($this->currentUser());
    $companies_by_code = [];
    foreach ($this->companyRepository->getAll() as $comp) {
      $companies_by_code[(string) $comp->code] = $comp;
    }

    $cards = [];
    foreach ($allowed_screens as $code => $screen) {
      $comp = $companies_by_code[$screen['company_code']] ?? NULL;
      $cards[] = [
        'code' => $code,
        'title' => (string) $screen['title'],
        'subtitle' => (string) $screen['subtitle'],
        'company_name' => $comp ? (string) $comp->short_name : strtoupper((string) $screen['company_code']),
        'categories' => $screen['categories'] ?? [],
        'refresh_seconds' => (int) ($screen['refresh_seconds'] ?? 60),
        'preview_url' => Url::fromRoute('puls_operations.screen_view', ['code' => $code])->toString(),
      ];
    }

    $session = $request->getSession();
    $generated_url = (string) $session->get('puls_operations.generated_kiosk_url', '');
    if ($generated_url !== '') {
      $session->remove('puls_operations.generated_kiosk_url');
    }

    $screen_titles = array_map(static fn(array $s): string => (string) $s['title'], $allowed_screens);
    $tokens = [];
    $active_tokens_count = 0;
    foreach ($this->tokenManager->listTokens(array_keys($allowed_screens)) as $row) {
      $id = (int) $row->id;
      $is_active = (int) $row->is_active === 1;
      if ($is_active) {
        $active_tokens_count++;
      }
      $tokens[] = [
        'id' => $id,
        'label' => (string) $row->label,
        'screen_title' => $screen_titles[$row->screen_code] ?? $row->screen_code,
        'screen_code' => (string) $row->screen_code,
        'allowed_ips' => trim((string) $row->allowed_ips) !== '' ? (string) $row->allowed_ips : 'Любой IP',
        'is_active' => $is_active,
        'last_seen' => (int) $row->last_seen_at > 0 ? date('d.m.Y H:i', (int) $row->last_seen_at) : 'Не подключался',
        'creator_name' => (string) ($row->creator_name ?: 'Система'),
        'revoke_url' => Url::fromRoute('puls_operations.screens_revoke', ['id' => $id])->toString(),
        'delete_url' => Url::fromRoute('puls_operations.screens_delete', ['id' => $id])->toString(),
      ];
    }

    return [
      '#theme' => 'puls_screens_hub',
      '#screens' => $cards,
      '#stats' => [
        'screens_count' => count($cards),
        'active_tokens' => $active_tokens_count,
        'total_tokens' => count($tokens),
      ],
      '#pair_form' => $this->formBuilder()->getForm(ScreenPairForm::class),
      '#direct_form' => $this->formBuilder()->getForm(ScreenDirectTokenForm::class),
      '#generated_url' => $generated_url,
      '#tokens' => $tokens,
      '#tv_url' => Url::fromRoute('puls_operations.tv_pair', [], ['absolute' => TRUE])->toString(),
      '#attached' => [
        'library' => ['puls_operations/kiosk'],
      ],
      '#cache' => [
        'contexts' => ['user', 'session'],
        'max-age' => 0,
      ],
    ];
  }

  /**
   * Отзывает активный токен устройства в 1 клик.
   */
  public function revoke(int $id): RedirectResponse {
    $this->assertCanManageToken($id);
    $this->tokenManager->revokeToken($id);
    $this->messenger()->addStatus('Доступ ТВ-устройства отозван.');
    return new RedirectResponse(Url::fromRoute('puls_operations.screens_hub')->toString());
  }

  /**
   * Удаляет запись ТВ-устройства.
   */
  public function delete(int $id): RedirectResponse {
    $this->assertCanManageToken($id);
    $this->tokenManager->deleteToken($id);
    $this->messenger()->addStatus('Запись ТВ-устройства удалена.');
    return new RedirectResponse(Url::fromRoute('puls_operations.screens_hub')->toString());
  }

  /**
   * Проверяет, что управляемый токен относится к экранам, доступным пользователю.
   */
  private function assertCanManageToken(int $id): void {
    $token = $this->tokenManager->loadToken($id);
    $allowed = $this->screenRegistry->getAllowedForAccount($this->currentUser());
    if (!$token || ($token->screen_code !== '' && !isset($allowed[(string) $token->screen_code]))) {
      throw new AccessDeniedHttpException('Нет прав на управление данным токеном.');
    }
  }

}
