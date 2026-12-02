<?php

declare(strict_types=1);

namespace Drupal\puls_core\EventSubscriber;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

//<editor-fold defaultstate="collapsed" desc="Описание: закрытие портала от анонимных запросов">
// Назначение: заменяет модуль anonymous_login из Drupal 7 — перенаправляет всех неавторизованных
// посетителей на страницу входа /user/login (включая 403 AccessDenied при прямом входе на / или /d/*),
// оставляя открытыми маршруты авторизации, системные ассеты, /tracker/* и киоск-экраны (/tv, /sc/*).
//</editor-fold>

/**
 * Подписчик закрытия анонимного доступа к порталу Puls.
 */
final class PulsAuthSubscriber implements EventSubscriberInterface {

  /**
   * Разрешённые для анонимных пользователей имена маршрутов.
   */
  private const ALLOWED_ROUTES = [
    'user.login',
    'user.login.http',
    'user.pass',
    'user.pass.http',
    'user.reset',
    'user.reset.login',
    'user.reset.form',
    'system.404',
    'system.css_asset',
    'system.js_asset',
  ];

  public function __construct(
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::REQUEST => ['onRequest', 28],
      KernelEvents::EXCEPTION => ['onException', 50],
    ];
  }

  /**
   * Перенаправляет анонимных пользователей на форму входа до выполнения контроллера.
   */
  public function onRequest(RequestEvent $event): void {
    if (!$event->isMainRequest() || $this->currentUser->isAuthenticated()) {
      return;
    }

    $request = $event->getRequest();
    $route_name = (string) $request->attributes->get('_route', '');
    if (in_array($route_name, self::ALLOWED_ROUTES, TRUE)) {
      return;
    }

    $path = $request->getPathInfo();
    if ($this->isPublicPath($path) || str_starts_with($path, '/api/')) {
      return;
    }

    $event->setResponse($this->buildLoginRedirect($request));
  }

  /**
   * Перехватывает 403 AccessDenied от AccessAwareRouter (priority 32) и уводит на /user/login.
   */
  public function onException(ExceptionEvent $event): void {
    if (
      !$event->isMainRequest()
      || $this->currentUser->isAuthenticated()
      || !($event->getThrowable() instanceof AccessDeniedHttpException)
    ) {
      return;
    }

    $request = $event->getRequest();
    $path = $request->getPathInfo();
    if ($this->isPublicPath($path) || str_starts_with($path, '/api/')) {
      return;
    }

    $event->setResponse($this->buildLoginRedirect($request));
  }

  private function isPublicPath(string $path): bool {
    return str_starts_with($path, '/user/login')
      || str_starts_with($path, '/user/password')
      || str_starts_with($path, '/user/reset')
      || str_starts_with($path, '/sites/')
      || str_starts_with($path, '/core/')
      || str_starts_with($path, '/themes/')
      || str_starts_with($path, '/tracker/')
      || $path === '/tv'
      || str_starts_with($path, '/tv/')
      || str_starts_with($path, '/sc/');
  }

  private function buildLoginRedirect(Request $request): RedirectResponse {
    $target = $request->getRequestUri();
    $path = $request->getPathInfo();

    // Удаляем query destination до формирования ответа, чтобы RedirectResponseSubscriber не зациклился.
    $request->query->remove('destination');

    $options = ($path !== '/' && $path !== '/dashboard')
      ? ['query' => ['destination' => $target]]
      : [];

    $login_url = Url::fromRoute('user.login', [], $options)->toString();
    return new RedirectResponse($login_url, 302);
  }

}
