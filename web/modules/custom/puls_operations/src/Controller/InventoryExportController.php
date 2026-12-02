<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_core\Service\PulsContextService;
use Drupal\puls_operations\Service\InventoryDataService;
use Drupal\puls_widgets\Export\SpreadsheetExporter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Контроллер выгрузки складских остатков в Excel (.xlsx).
 */
final class InventoryExportController extends ControllerBase {

  private const TARGET_WIDGET_MAP = [
    'brief' => 'inventory.remains_brief',
    'critical' => 'inventory.critical_remains',
  ];

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly PulsContextService $contextService,
    private readonly InventoryDataService $inventoryDataService,
    private readonly SpreadsheetExporter $exporter,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_core.access_manager'),
      $container->get('puls_core.context_service'),
      $container->get('puls_operations.inventory_data'),
      $container->get('puls_widgets.spreadsheet_exporter'),
    );
  }

  public function access(string $target, AccountInterface $account): AccessResultInterface {
    $wid = self::TARGET_WIDGET_MAP[$target] ?? '';
    return AccessResult::allowedIf($wid !== '' && $this->accessManager->canAccessWidget($account, $wid))
      ->cachePerUser();
  }

  public function export(string $target): Response {
    $company = $this->contextService->getActiveCompany();
    $period = $this->contextService->getActivePeriod($company);
    $year = (int) $period['year'];
    $month = (int) $period['month'];

    if ($target === 'brief') {
      $brief = $this->inventoryDataService->getRemainsBriefBlock($company ? [(int) $company->id] : [], $year, $month);
      $headers = array_merge(['Категория'], $brief['labels']);
      $rows = [];
      foreach ($brief['table_rows'] as $item) {
        $cells = [$item['category']];
        foreach ($item['months'] as $val) {
          $cells[] = ['value' => round((float) $val, 2), 'format' => 'decimal1'];
        }
        $rows[] = ['cells' => $cells];
      }
      return $this->exporter->downloadXlsx(sprintf('puls-remains-brief-%04d-%02d.xlsx', $year, $month), [
        ['title' => 'Остатки по категориям', 'headers' => $headers, 'rows' => $rows],
      ]);
    }

    $report = $this->inventoryDataService->getCriticalRemainsReport();
    $rows = [];
    foreach ($report['warehouses'] as $wh) {
      foreach ($wh['items'] as $item) {
        $statusLabel = match ($item['status']) {
          'expired' => 'Просрочено',
          'lt90' => 'Менее 90 дн.',
          'lt180' => 'Менее 180 дн.',
          default => 'В сроке',
        };
        $rows[] = [
          'cells' => [
            $wh['name'],
            $item['nom_name'],
            $item['artikul'],
            $item['exp_date'],
            $item['days_left'] !== NULL ? ['value' => $item['days_left'], 'format' => 'int'] : '',
            $statusLabel,
            ['value' => round($item['quantity'], 2), 'format' => 'decimal2'],
            $item['unit'],
            ['value' => round($item['sum'], 2), 'format' => 'decimal2'],
          ],
        ];
      }
    }

    return $this->exporter->downloadXlsx('puls-critical-remains-' . ($report['snapshot_date'] ?: date('Y-m-d')) . '.xlsx', [
      [
        'title' => 'Сроки годности ТД',
        'headers' => ['Склад', 'Номенклатура', 'Артикул', 'Годен до', 'Осталось дн.', 'Статус', 'Кол-во', 'Ед.', 'Сумма, ₽'],
        'rows' => $rows,
      ],
    ]);
  }

}
