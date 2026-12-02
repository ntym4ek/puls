<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_core\Service\PulsContextService;
use Drupal\puls_operations\Service\DebtDataService;
use Drupal\puls_widgets\Export\SpreadsheetExporter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Контроллер выгрузки таблиц раздела «Задолженность» в нативный Excel (.xlsx).
 */
final class DebtExportController extends ControllerBase {

  private const TARGET_WIDGET_MAP = [
    'debitors' => 'debt.debitors_dynamics',
    'creditors' => 'debt.creditors_dynamics',
    'credits_loans' => 'debt.credits_loans',
    'credits_13pts' => 'debt.credits_13pts',
    'registry' => 'debt.registry',
  ];

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly PulsContextService $contextService,
    private readonly DebtDataService $debtDataService,
    private readonly SpreadsheetExporter $exporter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_core.access_manager'),
      $container->get('puls_core.context_service'),
      $container->get('puls_operations.debt_data'),
      $container->get('puls_widgets.spreadsheet_exporter'),
    );
  }

  /**
   * Проверяет право доступа пользователя на выгружаемый виджет.
   */
  public function access(string $target, AccountInterface $account): AccessResultInterface {
    $widget_id = self::TARGET_WIDGET_MAP[$target] ?? '';
    if ($widget_id === '') {
      return AccessResult::forbidden()->cachePerUser();
    }
    return AccessResult::allowedIf($this->accessManager->canAccessWidget($account, $widget_id))
      ->cachePerUser();
  }

  /**
   * Формирует и отдаёт файл .xlsx для выбранной таблицы раздела «Задолженность».
   */
  public function export(string $target): Response {
    $company = $this->contextService->getActiveCompany();
    $period = $this->contextService->getActivePeriod($company);
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $code = $company ? (string) $company->code : 'all';

    $scope = $this->debtDataService->resolveLegalScope($company);
    $dates = $this->debtDataService->buildSnapshotDates($year, $month);
    $company_ids = $scope['ids'];

    $filename = sprintf('puls-debt-%s-%s-%04d-%02d.xlsx', $target, $code, $year, $month);

    return match ($target) {
      'debitors' => $this->exportMatrix(
        $filename,
        'Дебиторская задолженность',
        $this->debtDataService->buildDebitorsBlock($company_ids, $dates)['rows'],
        $dates['labels'],
        FALSE,
      ),
      'creditors' => $this->exportMatrix(
        $filename,
        'Кредиторская задолженность',
        $this->debtDataService->buildCreditorsBlock($company_ids, $dates)['rows'],
        $dates['labels'],
        FALSE,
      ),
      'credits_loans' => $this->exportMatrix(
        $filename,
        'Кредиты и займы',
        $this->debtDataService->buildCreditsLoansBlock($company_ids, $dates)['rows'],
        $dates['labels'],
        TRUE,
      ),
      'credits_13pts' => $this->export13Points(
        $filename,
        $this->debtDataService->buildCredits13PtsBlock($company_ids, $year)['rows'],
        $year,
      ),
      'registry' => $this->exportRegistry(
        $filename,
        $this->debtDataService->getDebtRegistry($company_ids, $dates['d_end']),
      ),
      default => throw new \InvalidArgumentException('Неизвестный объект экспорта: ' . $target),
    };
  }

  private function exportMatrix(
    string $filename,
    string $sheet_title,
    array $rows,
    array $date_labels,
    bool $with_unpaid,
  ): Response {
    $headers = [
      'Показатель / Контрагент',
      $date_labels['d_prev_year_start'] . ', млн ₽',
      $date_labels['d_yoy'] . ', млн ₽',
      $date_labels['d_start'] . ', млн ₽',
      $date_labels['d_end'] . ', млн ₽',
      'Δ к нач. года, млн ₽',
    ];
    if ($with_unpaid) {
      $headers[] = 'Неопл. % по займам, млн ₽';
    }

    $export_rows = [];
    foreach ($rows as $row) {
      $cells = [
        $row['label'],
        ['value' => round(((float) $row['d_prev_year_start']) / 1_000_000, 2), 'format' => 'decimal1'],
        ['value' => round(((float) $row['d_yoy']) / 1_000_000, 2), 'format' => 'decimal1'],
        ['value' => round(((float) $row['d_start']) / 1_000_000, 2), 'format' => 'decimal1'],
        ['value' => round(((float) $row['d_end']) / 1_000_000, 2), 'format' => 'decimal1'],
        ['value' => round(((float) $row['delta_start']) / 1_000_000, 2), 'format' => 'decimal1'],
      ];
      if ($with_unpaid) {
        $cells[] = $row['unpaid_interest'] !== NULL
          ? ['value' => round(((float) $row['unpaid_interest']) / 1_000_000, 2), 'format' => 'decimal1']
          : '';
      }
      $export_rows[] = [
        'cells' => $cells,
        'is_group' => !empty($row['is_group']),
        'indent' => (int) ($row['indent'] ?? 0),
      ];
    }

    return $this->exporter->downloadXlsx($filename, [
      [
        'title' => $sheet_title,
        'headers' => $headers,
        'rows' => $export_rows,
      ],
    ]);
  }

  private function export13Points(string $filename, array $rows, int $year): Response {
    $headers = ['Дата среза', 'План (лимит), млн ₽', 'Факт, млн ₽', 'Отклонение, млн ₽', '% лимита'];
    $export_rows = [];
    foreach ($rows as $row) {
      $export_rows[] = [
        'cells' => [
          $row['label'],
          $row['plan'] !== NULL ? ['value' => round(((float) $row['plan']) / 1_000_000, 2), 'format' => 'decimal1'] : '',
          $row['fact'] !== NULL ? ['value' => round(((float) $row['fact']) / 1_000_000, 2), 'format' => 'decimal1'] : '',
          $row['diff'] !== NULL ? ['value' => round(((float) $row['diff']) / 1_000_000, 2), 'format' => 'decimal1'] : '',
          $row['pct'] !== NULL ? ['value' => (float) $row['pct'], 'format' => 'decimal1'] : '',
        ],
      ];
    }

    return $this->exporter->downloadXlsx($filename, [
      [
        'title' => 'Кредиты 13 точек ' . $year,
        'headers' => $headers,
        'rows' => $export_rows,
      ],
    ]);
  }

  private function exportRegistry(string $filename, array $registry): Response {
    $headers = [
      'Контрагент',
      'ИНН',
      'Группа',
      'Договор',
      'Предприятие',
      'Документ',
      'Дата док.',
      'Срок оплаты',
      'Сумма док., ₽',
      'Остаток долга, ₽',
      'Просрочка, дн.',
      'Юр. работа',
    ];

    $export_rows = [];
    foreach ($registry['clients'] as $client) {
      foreach ($client['contracts'] as $contract) {
        foreach ($contract['docs'] as $doc) {
          $export_rows[] = [
            'cells' => [
              $client['name'],
              $client['inn'] ?? '',
              $client['client_group'],
              $contract['title'],
              $doc['company_short'],
              $doc['doc_num'],
              $doc['doc_date'],
              $doc['due_date'],
              ['value' => round((float) $doc['doc_amount'], 2), 'format' => 'int'],
              ['value' => round((float) $doc['debt_amount'], 2), 'format' => 'int'],
              ['value' => (int) $doc['overdue_days'], 'format' => 'int'],
              !empty($doc['in_legal']) ? 'Да' : 'Нет',
            ],
          ];
        }
      }
    }

    return $this->exporter->downloadXlsx($filename, [
      [
        'title' => 'Реестр реализаций ДЗ',
        'headers' => $headers,
        'rows' => $export_rows,
      ],
    ]);
  }

}
