<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_operations\Screen\KioskTokenManager;
use Drupal\puls_operations\Screen\ScreenRegistry;
use Drupal\puls_operations\Service\ScreenDataService;
use Drupal\puls_storage\Repository\CompanyRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

//<editor-fold defaultstate="collapsed" desc="Описание: контроллер публичных маршрутов ТВ-киосков (/tv и /sc/{code})">
// Назначение:
//   - /tv: выдаёт телевизору 6-значный PIN и device cookie для удалённой привязки из /screens;
//   - /api/puls/tv/poll: проверяет завершение привязки без перезагрузки страницы;
//   - /sc/{code}: проверяет токен (?k= или cookie) или права авторизованного пользователя,
//     фиксирует HttpOnly-cookie на 1 год через KioskCookieSubscriber и рендерит табло /sc/prod и /sc/sm;
//   - /api/puls/sc/{code}/data: возвращает JSON обновления для цехового экрана Агрохимиката.
//</editor-fold>

/**
 * Контроллер ТВ-экранов и привязки без пользовательской сессии.
 */
final class KioskController extends ControllerBase {

  public function __construct(
    private readonly ScreenRegistry $screenRegistry,
    private readonly KioskTokenManager $tokenManager,
    private readonly ScreenDataService $screenData,
    private readonly PulsAccessManager $accessManager,
    private readonly CompanyRepository $companyRepository,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_operations.screen_registry'),
      $container->get('puls_operations.kiosk_token_manager'),
      $container->get('puls_operations.screen_data'),
      $container->get('puls_core.access_manager'),
      $container->get('puls_storage.company_repository'),
    );
  }

  /**
   * Страница ожидания привязки ТВ по PIN-коду (/tv).
   */
  public function tvPair(Request $request): array|RedirectResponse {
    $existing_token = $this->tokenManager->validateRequest($request, '');
    if ($existing_token && $existing_token->screen_code !== '') {
      return new RedirectResponse(Url::fromRoute('puls_operations.screen_view', [
        'code' => (string) $existing_token->screen_code,
      ])->toString());
    }

    $session = $this->tokenManager->createOrReusePairingSession(
      $request->cookies->get(KioskTokenManager::COOKIE_DEVICE),
    );

    $this->queueCookie($request, KioskTokenManager::COOKIE_DEVICE, $session['device_id'], time() + 1800);

    return [
      '#theme' => 'puls_tv_pair',
      '#pin' => $session['formatted_pin'],
      '#device_id' => $session['device_id'],
      '#poll_url' => Url::fromRoute('puls_operations.tv_poll')->toString(),
      '#attached' => [
        'library' => [
          'base11/layout-kiosk',
          'puls_operations/kiosk',
        ],
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * JSON-поллинг статуса привязки PIN на странице /tv.
   */
  public function tvPoll(Request $request): JsonResponse {
    $device_id = trim((string) ($request->query->get('device') ?: $request->cookies->get(KioskTokenManager::COOKIE_DEVICE, '')));
    $status = $this->tokenManager->pollPairingStatus($device_id);

    if (($status['status'] ?? '') === 'paired' && !empty($status['screen_code']) && !empty($status['token'])) {
      $status['redirect'] = Url::fromRoute('puls_operations.screen_view', [
        'code' => (string) $status['screen_code'],
      ], [
        'query' => ['k' => (string) $status['token']],
      ])->toString();
      unset($status['token']);
    }

    return new JsonResponse($status);
  }

  /**
   * Полноэкранная ТВ-панель /sc/{code}.
   */
  public function screenView(string $code, Request $request): array {
    $screen = $this->screenRegistry->get($code);
    if (!$screen) {
      throw new NotFoundHttpException('Инфоэкран не найден.');
    }

    $token_record = $this->tokenManager->validateRequest($request, $code);
    $has_user_access = $this->canCurrentUserPreview($screen);

    if (!$token_record && !$has_user_access) {
      $request->attributes->set('_puls_kiosk_status', 403);
      return [
        '#theme' => 'puls_kiosk_denied',
        '#screen' => $screen,
        '#tv_url' => Url::fromRoute('puls_operations.tv_pair')->toString(),
        '#attached' => [
          'library' => ['base11/layout-kiosk'],
        ],
        '#cache' => ['max-age' => 0],
      ];
    }

    // Если передан валидный query-токен ?k=..., сохраняем его в HttpOnly-cookie на 1 год.
    $raw_k = trim((string) $request->query->get('k', ''));
    if ($raw_k !== '' && $token_record) {
      $this->queueCookie($request, KioskTokenManager::COOKIE_TOKEN, $raw_k, time() + 31536000);
    }

    return $this->buildScreenRenderArray($code, $screen, $request);
  }

  /**
   * JSON-обновление данных для инфоэкранов (/api/puls/sc/{code}/data).
   */
  public function screenLiveData(string $code, Request $request): JsonResponse {
    $screen = $this->screenRegistry->get($code);
    if (!$screen) {
      return new JsonResponse(['error' => 'not_found'], 404);
    }

    $token_record = $this->tokenManager->validateRequest($request, $code);
    if (!$token_record && !$this->canCurrentUserPreview($screen)) {
      return new JsonResponse(['error' => 'forbidden'], 403);
    }

    if ($code === 'prod') {
      return new JsonResponse([
        'status' => 'ok',
        'data' => $this->screenData->getProductionScreenData(),
      ]);
    }

    return new JsonResponse([
      'status' => 'ok',
      'data' => $this->screenData->getSmolaScreenData(),
    ]);
  }

  /**
   * Заголовок маршрута /sc/{code}.
   */
  public function screenTitle(string $code): string {
    $screen = $this->screenRegistry->get($code);
    return $screen ? (string) $screen['title'] : 'Инфоэкран';
  }

  /**
   * Проверяет предпросмотр экрана авторизованным пользователем портала.
   */
  private function canCurrentUserPreview(array $screen): bool {
    $account = $this->currentUser();
    if ($account->isAnonymous()) {
      return FALSE;
    }
    if ($this->accessManager->isAdmin($account)) {
      return TRUE;
    }
    $company = $this->companyRepository->getByCode((string) ($screen['company_code'] ?? ''));
    return $company ? $this->accessManager->canAccessCompany($account, (int) $company->id) : FALSE;
  }

  /**
   * Планирует установку HttpOnly-cookie на итоговый HTTP-ответ.
   */
  private function queueCookie(Request $request, string $name, string $value, int $expires): void {
    $cookies = $request->attributes->get('_puls_kiosk_cookies', []);
    if (!is_array($cookies)) {
      $cookies = [];
    }
    $cookies[] = Cookie::create(
      $name,
      $value,
      $expires,
      '/',
      NULL,
      $request->isSecure(),
      TRUE,
      FALSE,
      Cookie::SAMESITE_LAX,
    );
    $request->attributes->set('_puls_kiosk_cookies', $cookies);
  }

  /**
   * Собирает render-массив инфоэкрана /sc/prod или /sc/sm.
   *
   * @return array<string, mixed>
   */
  private function buildScreenRenderArray(string $code, array $screen, Request $request): array {
    $hub_url = $this->currentUser()->isAuthenticated()
      ? Url::fromRoute('puls_operations.screens_hub')->toString()
      : '';

    if ($code === 'prod') {
      return [
        '#theme' => 'puls_screen_prod',
        '#screen' => $screen,
        '#data' => $this->screenData->getProductionScreenData(),
        '#data_url' => Url::fromRoute('puls_operations.screen_live_data', ['code' => 'prod'])->toString(),
        '#hub_url' => $hub_url,
        '#attached' => [
          'library' => [
            'base11/layout-kiosk',
            'puls_operations/kiosk',
          ],
        ],
        '#cache' => ['max-age' => 0],
      ];
    }

    $year = $request->query->has('year') ? (int) $request->query->get('year') : NULL;
    $month = $request->query->has('month') ? (int) $request->query->get('month') : NULL;

    return [
      '#theme' => 'puls_screen_sm',
      '#screen' => $screen,
      '#data' => $this->screenData->getSmolaScreenData($year, $month),
      '#hub_url' => $hub_url,
      '#attached' => [
        'library' => [
          'base11/layout-kiosk',
          'base11/echarts',
          'puls_operations/kiosk',
        ],
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

}
