<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Section;

use Drupal\Core\Url;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_core\Registry\WidgetRegistry;
use Drupal\puls_core\Section\SectionBuilderInterface;
use Drupal\puls_reports\Service\FinanceDataService;
use Drupal\puls_reports\Service\HrDataService;
use Drupal\puls_reports\Service\InvestmentsDataService;
use Drupal\puls_reports\Service\OverviewDataService;
use Drupal\puls_reports\Service\ProductionDataService;
use Drupal\puls_reports\Service\SalesDataService;
use Drupal\puls_widgets\Chart\EChartsBuilder;
use Drupal\puls_widgets\Note\ReportNoteRepository;
use Drupal\puls_widgets\Widget\WidgetCardBuilder;

//<editor-fold defaultstate="collapsed" desc="Описание: построитель раздела «Сводка» (/d/overview)">
// Назначение: формирует единый стартовый экран для любой выбранной компании:
//   1) ряд ключевых KPI-плиток (base11:stat-card);
//   2) блок закреплённых пользователем избранных графиков (★ На главную),
//      отфильтрованный по доступности виджетов для текущего контекста предприятия.
//</editor-fold>

/**
 * Построитель секции «Сводка» (/d/overview).
 */
final class OverviewSectionBuilder implements SectionBuilderInterface {

  public function __construct(
    private readonly OverviewDataService $overviewData,
    private readonly SalesDataService $salesData,
    private readonly FinanceDataService $financeData,
    private readonly ProductionDataService $productionData,
    private readonly InvestmentsDataService $investmentsData,
    private readonly HrDataService $hrData,
    private readonly PulsAccessManager $accessManager,
    private readonly WidgetRegistry $widgetRegistry,
    private readonly EChartsBuilder $chartsBuilder,
    private readonly WidgetCardBuilder $cardBuilder,
    private readonly ReportNoteRepository $noteRepository,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getSectionId(): string {
    return 'overview';
  }

  /**
   * {@inheritdoc}
   */
  public function build(array $context): array {
    $company = $context['company'] ?? NULL;
    if (!$company) {
      return [];
    }

    $period = $context['period'];
    $widgets = $context['widgets'] ?? [];
    $account = $context['account'];
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $company_id = (int) $company->id;
    $company_code = (string) $company->code;

    $build = [
      '#attached' => [
        'library' => ['puls_widgets/dashboard_widgets'],
      ],
    ];

    if (isset($widgets['overview.kpi_summary'])) {
      $cards = $this->overviewData->buildKpiCards($company, $period);
      $build['kpis'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['puls-kpi-row']],
        '#puls_widget_id' => 'overview.kpi_summary',
        '#puls_widget_title' => $widgets['overview.kpi_summary']['title'] ?? 'Сводные KPI-карточки периода',
      ];
      foreach ($cards as $idx => $kpi) {
        $build['kpis']['card_' . $idx] = [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => $kpi['label'],
            'value' => $kpi['value'],
            'delta' => $kpi['delta'],
            'trend' => $kpi['trend'],
            'caption' => $company->short_name . ' · ' . sprintf('%02d.%d', $month, $year),
          ],
        ];
      }
    }

    if (isset($widgets['overview.favorites'])) {
      $fav_ids = $this->accessManager->getUserFavorites($account);
      $fav_cards = [];
      $applicable_ids = [];
      foreach ($fav_ids as $wid) {
        if ($wid === 'overview.kpi_summary' || $wid === 'overview.favorites') {
          continue;
        }
        $def = $this->widgetRegistry->get($wid);
        if (!$def) {
          continue;
        }
        if (!empty($def['company_codes']) && !in_array($company_code, $def['company_codes'], TRUE)) {
          continue;
        }
        $applicable_ids[$wid] = $def;
      }

      $notes = $applicable_ids !== []
        ? $this->noteRepository->getNotesForSection(array_keys($applicable_ids), $company_id, sprintf('%04d-%02d-01', $year, $month))
        : [];

      $query_ctx = ['company' => $company_code, 'month' => $month, 'year' => $year];
      foreach ($applicable_ids as $wid => $def) {
        $card = $this->buildFavoriteWidgetCard($wid, $def, $company, $period, $notes[$wid] ?? NULL, $query_ctx);
        if ($card !== NULL) {
          $fav_cards[$wid] = $card;
        }
      }

      $build['favorites'] = [
        '#theme' => 'puls_overview_favorites',
        '#cards' => $fav_cards,
      ];
    }

    return $build;
  }

  /**
   * Формирует карточку избранного виджета для отображения на Сводке.
   */
  private function buildFavoriteWidgetCard(
    string $widget_id,
    array $def,
    object $company,
    array $period,
    ?object $note,
    array $query_ctx,
  ): ?array {
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $company_id = (int) $company->id;
    $export_url = Url::fromRoute('puls_reports.export_widget', ['widget_id' => $widget_id], ['query' => $query_ctx])->toString();

    return match ($widget_id) {
      'sales.gk_ship' => $this->buildPlanFactCard($def, $company_id, $period, $this->salesData->getGkShipByEnterprise($year, $month), $note, $export_url, 'млн ₽'),
      'sales.ship_yoy' => $this->buildYoYCard($def, $company_id, $period, $this->salesData->getShipYoY($company, $year), $note, $export_url),
      'sales.ship_plan_fact' => $this->buildPlanFactCard($def, $company_id, $period, $this->salesData->getShipPlanFact($company, $year), $note, $export_url, 'млн ₽'),
      'finance.gk_cash_income' => $this->buildPlanFactCard($def, $company_id, $period, $this->financeData->getGkSummaryMetric('manual.gk_cash_income', $year, $month), $note, $export_url, 'млн ₽'),
      'finance.gk_result' => $this->buildPlanFactCard($def, $company_id, $period, $this->financeData->getGkSummaryMetric('manual.gk_result', $year, $month), $note, $export_url, 'млн ₽'),
      'finance.cash_income_yoy' => $this->buildYoYCard($def, $company_id, $period, $this->financeData->getCashIncomeYoY($company, $year), $note, $export_url),
      'finance.cash_income_plan_fact' => $this->buildPlanFactCard($def, $company_id, $period, $this->financeData->getCashIncomePlanFact($company, $year), $note, $export_url, 'млн ₽'),
      'production.plan_fact' => $this->buildPlanFactCard($def, $company_id, $period, $this->productionData->getProductionPlanFact($company, $year), $note, $export_url, 'тыс. ед.'),
      'investments.plan_fact' => $this->buildPlanFactCard($def, $company_id, $period, $this->investmentsData->getPlanFactChartData($company, $year), $note, $export_url, 'млн ₽'),
      'hr.headcount_dynamics' => $this->buildPlanFactCard($def, $company_id, $period, $this->hrData->getMonthlyUnitsMetric('hr.headcount_dynamics', $company, $year, 'чел.'), $note, $export_url, 'чел.'),
      default => NULL,
    };
  }

  /**
   * Вспомогательный рендер план-факт карточки для избранного.
   */
  private function buildPlanFactCard(array $def, int $company_id, array $period, array $payload, ?object $note, string $export_url, string $unit): array {
    return $this->cardBuilder->build([
      'widget' => $def,
      'company_id' => $company_id,
      'period' => $period,
      'subtitle' => sprintf('%02d.%d · %s', (int) $period['month'], (int) $period['year'], $unit),
      'data_source' => $payload['data_source'] ?? NULL,
      'chart_config' => $this->chartsBuilder->buildPlanFactChart([
        'labels' => $payload['labels'],
        'plan' => $payload['plan'],
        'fact' => $payload['fact'],
        'unit' => $unit,
      ]),
      'chart_height' => '260px',
      'table' => [
        '#theme' => 'puls_report_matrix_table',
        '#headers' => $payload['table']['headers'] ?? [],
        '#rows' => $payload['table']['export_rows'] ?? ($payload['table']['rows'] ?? []),
      ],
      'allow_mode_switch' => TRUE,
      'note' => $note,
      'export_xlsx_url' => $export_url,
    ]);
  }

  /**
   * Вспомогательный рендер YoY-карточки для избранного.
   */
  private function buildYoYCard(array $def, int $company_id, array $period, array $payload, ?object $note, string $export_url): array {
    return $this->cardBuilder->build([
      'widget' => $def,
      'company_id' => $company_id,
      'period' => $period,
      'subtitle' => 'Сезонное сравнение, млн ₽',
      'data_source' => $payload['data_source'] ?? NULL,
      'chart_config' => $this->chartsBuilder->buildYoYSeasonChart([
        'labels' => $payload['labels'],
        'series' => $payload['series'],
        'unit' => 'млн ₽',
      ]),
      'chart_height' => '260px',
      'table' => [
        '#theme' => 'puls_report_matrix_table',
        '#headers' => $payload['table']['headers'] ?? [],
        '#rows' => $payload['table']['rows'] ?? [],
      ],
      'allow_mode_switch' => TRUE,
      'note' => $note,
      'export_xlsx_url' => $export_url,
    ]);
  }

}
