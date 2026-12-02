<?php

declare(strict_types=1);

namespace Drupal\puls_tracker\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\puls_tracker\Service\QrCodeSvgGenerator;
use Drupal\puls_tracker\Service\TrackerService;
use Drupal\puls_widgets\Chart\EChartsBuilder;
use Drupal\puls_widgets\Export\SpreadsheetExporter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Контроллер реестра QR-ссылок, статистики переходов и отдачи SVG QR-кодов.
 */
final class TrackerAdminController extends ControllerBase {

  public function __construct(
    private readonly TrackerService $trackerService,
    private readonly QrCodeSvgGenerator $qrGenerator,
    private readonly EChartsBuilder $chartsBuilder,
    private readonly SpreadsheetExporter $exporter,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_tracker.service'),
      $container->get('puls_tracker.qr_generator'),
      $container->get('puls_widgets.echarts_builder'),
      $container->get('puls_widgets.spreadsheet_exporter'),
    );
  }

  /**
   * Страница списка всех ссылок QR-трекера (/admin/puls/tracker).
   *
   * @return array<string, mixed>
   */
  public function overview(Request $request): array {
    $search = trim((string) $request->query->get('q', ''));
    $rows = $this->trackerService->listLinks($search);
    $baseUrl = $request->getSchemeAndHttpHost();

    $totalClicks = 0;
    $activeCount = 0;
    $links = [];
    foreach ($rows as $row) {
      $id = (int) $row->id;
      $clicks = (int) $row->clicks_count;
      $totalClicks += $clicks;
      if ((int) $row->is_active === 1) {
        $activeCount++;
      }
      $links[] = [
        'id' => $id,
        'title' => (string) $row->title,
        'outbound_url' => (string) $row->outbound_url,
        'resolved_url' => $this->trackerService->sanitizeOutboundUrl((string) $row->outbound_url),
        'source_name' => (string) $row->source_name,
        'note' => (string) ($row->note ?? ''),
        'is_active' => (int) $row->is_active === 1,
        'clicks_count' => $clicks,
        'last_click' => (int) $row->last_click_at > 0 ? date('d.m.Y H:i', (int) $row->last_click_at) : '—',
        'short_path' => '/tracker/' . $id,
        'short_url' => $baseUrl . '/tracker/' . $id,
        'qr_url' => Url::fromRoute('puls_tracker.qr_svg', ['id' => $id])->toString(),
        'stats_url' => Url::fromRoute('puls_tracker.stats', ['id' => $id])->toString(),
        'edit_url' => Url::fromRoute('puls_tracker.edit', ['id' => $id])->toString(),
        'delete_url' => Url::fromRoute('puls_tracker.delete', ['id' => $id])->toString(),
      ];
    }

    return [
      '#theme' => 'puls_tracker_admin',
      '#links' => $links,
      '#stats' => [
        'total_links' => count($links),
        'active_links' => $activeCount,
        'total_clicks' => $totalClicks,
      ],
      '#search' => $search,
      '#add_url' => Url::fromRoute('puls_tracker.add')->toString(),
      '#base_tracker_url' => $baseUrl . '/tracker/',
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Страница статистики переходов по конкретной ссылке (/admin/puls/tracker/{id}/stats).
   *
   * @return array<string, mixed>
   */
  public function stats(int $id, Request $request): array {
    $link = $this->trackerService->getLink($id);
    if (!$link) {
      throw new NotFoundHttpException();
    }

    $stats = $this->trackerService->getLinkStats($id);
    $shortUrl = $request->getSchemeAndHttpHost() . '/tracker/' . $id;

    $chartConfig = $this->chartsBuilder->buildPointInTimeChart([
      'labels' => $stats['daily_labels'],
      'series' => [
        ['name' => 'Переходы', 'data' => $stats['daily_counts'], 'color' => '#2563eb'],
      ],
      'unit' => 'шт.',
    ]);

    $clicksView = [];
    foreach (array_slice($stats['clicks'], 0, 100) as $cl) {
      $clicksView[] = [
        'time' => date('d.m.Y H:i:s', (int) $cl->clicked_at),
        'referer' => (string) $cl->referer,
        'user_agent' => (string) $cl->user_agent,
      ];
    }

    return [
      '#theme' => 'puls_tracker_stats',
      '#attached' => ['library' => ['base11/echarts']],
      '#link' => [
        'id' => $id,
        'title' => (string) $link->title,
        'outbound_url' => (string) $link->outbound_url,
        'resolved_url' => $this->trackerService->sanitizeOutboundUrl((string) $link->outbound_url),
        'source_name' => (string) $link->source_name,
        'clicks_count' => (int) $link->clicks_count,
        'last_click' => (int) $link->last_click_at > 0 ? date('d.m.Y H:i', (int) $link->last_click_at) : '—',
      ],
      '#stats' => [
        'last_30d' => $stats['last_30d'],
        'top_referers' => $stats['top_referers'],
        'clicks' => $clicksView,
      ],
      '#chart_config_json' => json_encode($chartConfig, JSON_UNESCAPED_UNICODE),
      '#short_url' => $shortUrl,
      '#qr_url' => Url::fromRoute('puls_tracker.qr_svg', ['id' => $id])->toString(),
      '#export_url' => Url::fromRoute('puls_tracker.export_stats', ['id' => $id])->toString(),
      '#back_url' => Url::fromRoute('puls_tracker.admin')->toString(),
      '#edit_url' => Url::fromRoute('puls_tracker.edit', ['id' => $id])->toString(),
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Выгружает статистику переходов по ссылке в Excel (.xlsx).
   */
  public function exportStats(int $id): Response {
    $link = $this->trackerService->getLink($id);
    if (!$link) {
      throw new NotFoundHttpException();
    }

    $stats = $this->trackerService->getLinkStats($id);
    $rows = [];
    foreach ($stats['clicks'] as $cl) {
      $rows[] = [
        'cells' => [
          date('d.m.Y H:i:s', (int) $cl->clicked_at),
          (string) $cl->referer,
          (string) $cl->user_agent,
        ],
      ];
    }

    return $this->exporter->downloadXlsx('puls-tracker-' . $id . '-clicks.xlsx', [
      [
        'title' => 'Переходы #' . $id,
        'headers' => ['Дата и время', 'Referer', 'User-Agent'],
        'rows' => $rows,
      ],
    ]);
  }

  /**
   * Генерирует и отдаёт сканируемый векторный SVG QR-код для ссылки /tracker/{id}.
   */
  public function qrSvg(int $id, Request $request): Response {
    $link = $this->trackerService->getLink($id);
    if (!$link) {
      throw new NotFoundHttpException();
    }

    $shortUrl = $request->getSchemeAndHttpHost() . '/tracker/' . $id;
    $svg = $this->qrGenerator->generateSvg($shortUrl);
    $download = $request->query->getBoolean('download');

    $headers = [
      'Content-Type' => 'image/svg+xml; charset=UTF-8',
      'Cache-Control' => 'public, max-age=3600',
    ];
    if ($download) {
      $headers['Content-Disposition'] = sprintf('attachment; filename="tracker-%d-qr.svg"', $id);
    }

    return new Response($svg, 200, $headers);
  }

}
