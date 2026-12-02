<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_operations\Service\ProcurementDataService;
use Drupal\puls_widgets\Export\SpreadsheetExporter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Контроллер выгрузки расчёта цен производителей КНР в Excel (.xlsx).
 */
final class ProcurementExportController extends ControllerBase {

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly ProcurementDataService $procurementDataService,
    private readonly SpreadsheetExporter $exporter,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_core.access_manager'),
      $container->get('puls_operations.procurement_data'),
      $container->get('puls_widgets.spreadsheet_exporter'),
    );
  }

  public function access(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($this->accessManager->canAccessWidget($account, 'procurement.china_prices'))
      ->cachePerUser();
  }

  public function export(Request $request): Response {
    $nomId = (int) $request->query->get('nom_id', 0);
    $currency = strtoupper(trim((string) $request->query->get('currency', 'RUB')));
    $analysis = $this->procurementDataService->getPriceAnalysis($nomId > 0 ? $nomId : NULL, $currency);

    $curr = $analysis['currency'];
    $rows = [];
    foreach ($analysis['points'] as $pt) {
      $rows[] = [
        'cells' => [
          $pt['date_formatted'],
          $pt['manufacturer'],
          ['value' => round($pt['price_cny'], 2), 'format' => 'decimal2'],
          ['value' => round($pt['delivery_china_usd'], 2), 'format' => 'decimal2'],
          ['value' => round($pt['customs_tax'], 2), 'format' => 'decimal1'],
          ['value' => round($pt['delivery_russia_rub'], 2), 'format' => 'decimal2'],
          ['value' => round($pt['rate_cny'], 4), 'format' => 'decimal2'],
          ['value' => round($pt['rate_usd'], 4), 'format' => 'decimal2'],
          ['value' => round($pt['price_rub'], 2), 'format' => 'decimal2'],
          ['value' => round($pt['price_currency'], 2), 'format' => 'decimal2'],
        ],
      ];
    }

    $nomSlug = $analysis['selected_nom'] ? (int) $analysis['selected_nom']['id'] : 0;
    return $this->exporter->downloadXlsx(sprintf('puls-china-prices-%d-%s.xlsx', $nomSlug, strtolower($curr)), [
      [
        'title' => 'Цены КНР (' . $curr . ')',
        'headers' => [
          'Дата',
          'Производитель',
          'Цена КНР, CNY',
          'Доставка КНР, USD',
          'Пошлина, %',
          'Доставка РФ, ₽',
          'Курс CNY',
          'Курс USD',
          'Итого с НДС, ₽',
          'Итого, ' . $curr,
        ],
        'rows' => $rows,
      ],
    ]);
  }

}
