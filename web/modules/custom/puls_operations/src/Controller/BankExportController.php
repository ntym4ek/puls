<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_operations\Service\BankDataService;
use Drupal\puls_widgets\Export\SpreadsheetExporter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Контроллер выгрузки банковских выписок дня в Excel (.xlsx).
 */
final class BankExportController extends ControllerBase {

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly BankDataService $bankDataService,
    private readonly SpreadsheetExporter $exporter,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_core.access_manager'),
      $container->get('puls_operations.bank_data'),
      $container->get('puls_widgets.spreadsheet_exporter'),
    );
  }

  public function access(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($this->accessManager->canAccessWidget($account, 'bank.daily_balances'))
      ->cachePerUser();
  }

  public function export(Request $request): Response {
    $date = trim((string) $request->query->get('date', ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
      $date = $this->bankDataService->getLatestDate();
    }

    $report = $this->bankDataService->getDailyReport($date);

    $summaryRows = [];
    $summaryRows[] = [
      'cells' => [
        'Итого по холдингу',
        '',
        ['value' => round($report['holding']['start'], 2), 'format' => 'decimal2'],
        ['value' => round($report['holding']['income'], 2), 'format' => 'decimal2'],
        ['value' => round($report['holding']['outcome'], 2), 'format' => 'decimal2'],
        ['value' => round($report['holding']['end'], 2), 'format' => 'decimal2'],
      ],
      'is_group' => TRUE,
    ];

    $docRows = [];
    foreach ($report['companies'] as $comp) {
      $summaryRows[] = [
        'cells' => [
          $comp['name'],
          'Всего по организации',
          ['value' => round($comp['start'], 2), 'format' => 'decimal2'],
          ['value' => round($comp['income'], 2), 'format' => 'decimal2'],
          ['value' => round($comp['outcome'], 2), 'format' => 'decimal2'],
          ['value' => round($comp['end'], 2), 'format' => 'decimal2'],
        ],
        'is_group' => TRUE,
      ];

      foreach ($comp['accounts'] as $acc) {
        $summaryRows[] = [
          'cells' => [
            $comp['name'],
            $acc['label'],
            ['value' => round($acc['start'], 2), 'format' => 'decimal2'],
            ['value' => round($acc['income'], 2), 'format' => 'decimal2'],
            ['value' => round($acc['outcome'], 2), 'format' => 'decimal2'],
            ['value' => round($acc['end'], 2), 'format' => 'decimal2'],
          ],
          'indent' => 1,
        ];

        foreach ($acc['docs'] as $doc) {
          $docRows[] = [
            'cells' => [
              $comp['name'],
              $acc['label'],
              $doc['time'],
              $doc['agent'],
              $doc['purpose'],
              ['value' => round($doc['income'], 2), 'format' => 'decimal2'],
              ['value' => round($doc['outcome'], 2), 'format' => 'decimal2'],
            ],
          ];
        }
      }
    }

    return $this->exporter->downloadXlsx('puls-bank-' . $date . '.xlsx', [
      [
        'title' => 'Остатки ' . $date,
        'headers' => ['Предприятие', 'Счёт / Тип', 'На начало дня, ₽', 'Приход, ₽', 'Расход, ₽', 'На конец дня, ₽'],
        'rows' => $summaryRows,
      ],
      [
        'title' => 'Документы дня',
        'headers' => ['Предприятие', 'Тип', 'Время', 'Контрагент', 'Назначение платежа', 'Приход, ₽', 'Расход, ₽'],
        'rows' => $docRows,
      ],
    ]);
  }

}
