<?php

declare(strict_types=1);

namespace Drupal\puls_operations\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

//<editor-fold defaultstate="collapsed" desc="Описание: установка HttpOnly-cookie и HTTP-статуса для маршрутов киоска">
// Назначение: прикрепляет Set-Cookie (puls_kiosk_token, puls_kiosk_device) и при необходимости
// статус 403 к финальному HtmlResponse контроллера KioskController, сохраняя подключение всех ассетов темы.
//</editor-fold>

/**
 * Подписчик ответа для кук и статусов ТВ-киосков.
 */
final class KioskCookieSubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::RESPONSE => ['onResponse', -10],
    ];
  }

  /**
   * Добавляет запланированные куки и код статуса к HTTP-ответу.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }

    $request = $event->getRequest();
    $response = $event->getResponse();

    $status = $request->attributes->get('_puls_kiosk_status');
    if (is_int($status) && $status >= 400) {
      $response->setStatusCode($status);
    }

    $cookies = $request->attributes->get('_puls_kiosk_cookies');
    if (is_array($cookies)) {
      foreach ($cookies as $cookie) {
        if ($cookie instanceof Cookie) {
          $response->headers->setCookie($cookie);
        }
      }
    }
  }

}
