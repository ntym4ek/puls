<?php

declare(strict_types=1);

namespace Drupal\puls_tracker\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\puls_tracker\Service\TrackerService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Публичный контроллер быстрого 302-редиректа /tracker/{id}.
 */
final class TrackerRedirectController extends ControllerBase {

  public function __construct(
    private readonly TrackerService $trackerService,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self($container->get('puls_tracker.service'));
  }

  /**
   * Логирует переход и мгновенно перенаправляет на целевой URL (или kccc.group).
   */
  public function redirectLink(int $id, Request $request): TrustedRedirectResponse {
    $referer = (string) $request->headers->get('referer', '');
    $userAgent = (string) $request->headers->get('user-agent', '');
    $targetUrl = $this->trackerService->trackAndResolveTarget($id, $referer, $userAgent);

    $response = new TrustedRedirectResponse($targetUrl, 302);
    $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    $response->headers->set('Pragma', 'no-cache');
    return $response;
  }

}
