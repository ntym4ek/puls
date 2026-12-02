<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Section;

use Drupal\Core\Url;
use Drupal\puls_core\Section\SectionBuilderInterface;
use Drupal\puls_operations\Service\BankDataService;
use Drupal\puls_widgets\Note\ReportNoteRepository;
use Drupal\puls_widgets\Widget\DataSourceFormatter;
use Drupal\puls_widgets\Widget\WidgetCardBuilder;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Построитель раздела «Банковские выписки» (/d/bank).
 */
final class BankSectionBuilder implements SectionBuilderInterface {

  public function __construct(
    private readonly BankDataService $bankDataService,
    private readonly WidgetCardBuilder $cardBuilder,
    private readonly ReportNoteRepository $noteRepository,
    private readonly RequestStack $requestStack,
  ) {}

  public function getSectionId(): string {
    return 'bank';
  }

  public function build(array $context): array {
    $company = $context['company'] ?? NULL;
    $period = $context['period'];
    $widgets = $context['widgets'] ?? [];
    $companyId = $company ? (int) $company->id : 0;
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $periodDate = sprintf('%04d-%02d-01', $year, $month);

    $request = $this->requestStack->getCurrentRequest();
    $requestedDate = $request ? trim((string) $request->query->get('date', '')) : '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedDate)) {
      $requestedDate = $this->bankDataService->getLatestDate();
    }

    $report = $this->bankDataService->getDailyReport($requestedDate);
    $holding = $report['holding'];
    $notes = $this->noteRepository->getNotesForSection(array_keys($widgets), $companyId, $periodDate);

    $build = [
      '#attached' => [
        'library' => [
          'puls_widgets/widgets',
          'puls_operations/debt_registry',
        ],
      ],
    ];

    if (isset($widgets['bank.daily_balances'])) {
      $build['kpis'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['grid', 'grid--4', 'puls-kpi-strip']],
        '#puls_widget_id' => 'bank.daily_balances',
        '#puls_widget_title' => 'KPI: ' . ($widgets['bank.daily_balances']['title'] ?? 'Банковские выписки'),
        'start' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Остаток на начало дня',
            'value' => $this->formatMln($holding['start']) . ' млн ₽',
            'delta' => 'На ' . $report['date_formatted'],
            'trend' => 'neutral',
          ],
        ],
        'income' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Поступления за день',
            'value' => $this->formatMln($holding['income']) . ' млн ₽',
            'delta' => 'Приход ДС по холдингу',
            'trend' => $holding['income'] > 0 ? 'up' : 'neutral',
          ],
        ],
        'outcome' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Списания за день',
            'value' => $this->formatMln($holding['outcome']) . ' млн ₽',
            'delta' => 'Документов: ' . $holding['docs_count'],
            'trend' => $holding['outcome'] > 0 ? 'down' : 'neutral',
          ],
        ],
        'end' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Остаток на конец дня',
            'value' => $this->formatMln($holding['end']) . ' млн ₽',
            'delta' => $this->formatDeltaMln($holding['end'] - $holding['start']) . ' млн за день',
            'trend' => ($holding['end'] - $holding['start']) >= 0 ? 'up' : 'down',
          ],
        ],
      ];
    }

    $build['grid'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['grid', 'grid--1', 'puls-widgets-grid']],
    ];

    if (isset($widgets['bank.daily_balances'])) {
      $queryBase = [
        'company' => $company?->code,
        'month' => $month,
        'year' => $year,
      ];
      $prevUrl = !empty($report['adjacent']['prev'])
        ? Url::fromRoute('puls_core.section', ['section' => 'bank'], ['query' => $queryBase + ['date' => $report['adjacent']['prev']]])->toString()
        : '';
      $nextUrl = !empty($report['adjacent']['next'])
        ? Url::fromRoute('puls_core.section', ['section' => 'bank'], ['query' => $queryBase + ['date' => $report['adjacent']['next']]])->toString()
        : '';

      $build['grid']['daily_balances'] = $this->cardBuilder->build([
        'widget' => $widgets['bank.daily_balances'],
        'company_id' => $companyId,
        'period' => $period,
        'subtitle' => 'Остатки и обороты по банкам, кассам и депозитам предприятий на ' . $report['date_formatted'],
        'badge' => 'Документов: ' . $holding['docs_count'],
        'data_source' => DataSourceFormatter::single('1c', 'Банковские выписки, касса и депозиты из 1С'),
        'table' => [
          '#theme' => 'puls_bank_registry',
          '#report' => $report,
          '#company_code' => (string) ($company?->code ?? 'gk'),
          '#month' => $month,
          '#year' => $year,
          '#prev_url' => $prevUrl,
          '#next_url' => $nextUrl,
          '#tree_key' => 'bank-registry',
        ],
        'default_mode' => 'table',
        'allow_mode_switch' => FALSE,
        'note' => $notes['bank.daily_balances'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_operations.bank_export', [], [
          'query' => $queryBase + ['date' => $requestedDate],
        ])->toString(),
        'col_span' => 2,
      ]);
    }

    return $build;
  }

  private function formatMln(float $rub): string {
    return number_format($rub / 1_000_000, 1, ',', ' ');
  }

  private function formatDeltaMln(float $rub): string {
    $val = round($rub / 1_000_000, 1);
    return ($val > 0 ? '+' : '') . number_format($val, 1, ',', ' ');
  }

}
