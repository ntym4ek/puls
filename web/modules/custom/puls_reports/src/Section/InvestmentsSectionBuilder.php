<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Section;

use Drupal\Core\Url;
use Drupal\puls_core\Section\SectionBuilderInterface;
use Drupal\puls_reports\Service\InvestmentsDataService;
use Drupal\puls_widgets\Chart\EChartsBuilder;
use Drupal\puls_widgets\Note\ReportNoteRepository;
use Drupal\puls_widgets\Widget\WidgetCardBuilder;

//<editor-fold defaultstate="collapsed" desc="Описание: построитель раздела «Инвестиции» (/d/investments)">
// Назначение: заменяет прежние JPG-слайды инвестиционной программы на таблицу направлений
// (investments.program) и график помесячного выполнения (investments.plan_fact) с Excel-вводом.
//</editor-fold>

/**
 * Построитель секции «Инвестиции» (/d/investments).
 */
final class InvestmentsSectionBuilder implements SectionBuilderInterface {

  public function __construct(
    private readonly InvestmentsDataService $investmentsData,
    private readonly EChartsBuilder $chartsBuilder,
    private readonly WidgetCardBuilder $cardBuilder,
    private readonly ReportNoteRepository $noteRepository,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getSectionId(): string {
    return 'investments';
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
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $company_id = (int) $company->id;
    $query_ctx = ['company' => (string) $company->code, 'month' => $month, 'year' => $year];

    $data = $this->investmentsData->buildSectionData($company, $period, array_keys($widgets));
    $notes = $this->noteRepository->getNotesForSection(
      array_keys($widgets),
      $company_id,
      sprintf('%04d-%02d-01', $year, $month),
    );

    $build = [
      '#attached' => [
        'library' => ['puls_widgets/dashboard_widgets'],
      ],
      'grid' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['grid', 'grid--2', 'puls-widgets-grid']],
      ],
    ];

    if (isset($widgets['investments.program'], $data['program'])) {
      $prog = $data['program'];
      $build['grid']['program'] = $this->cardBuilder->build([
        'widget' => $widgets['investments.program'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => sprintf('Исполнение инвестпроектов за период 01–%02d.%d (млн ₽)', $month, $year),
        'badge' => $prog['has_data'] ? 'млн ₽' : 'Ожидает ввода',
        'data_source' => $prog['data_source'] ?? NULL,
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $prog['table']['headers'],
          '#rows' => $prog['table']['export_rows'],
          '#empty_text' => 'Данные инвестиционной программы на ' . sprintf('%02d.%d', $month, $year) . ' ещё не внесены. Нажмите «Ввод» для вставки таблицы из Excel.',
        ],
        'default_mode' => 'table',
        'allow_mode_switch' => FALSE,
        'note' => $notes['investments.program'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'investments.program'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['investments.plan_fact'], $data['plan_fact'])) {
      $pf = $data['plan_fact'];
      $build['grid']['plan_fact'] = $this->cardBuilder->build([
        'widget' => $widgets['investments.plan_fact'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => 'Помесячный график капитальных вложений за ' . $year . ' г. (млн ₽)',
        'badge' => $pf['has_data'] ? 'млн ₽' : 'Ожидает ввода',
        'data_source' => $pf['data_source'] ?? NULL,
        'chart_config' => $pf['has_data'] ? $this->chartsBuilder->buildPlanFactChart([
          'labels' => $pf['labels'],
          'plan' => $pf['plan'],
          'fact' => $pf['fact'],
          'unit' => 'млн ₽',
        ]) : [],
        'chart_height' => '290px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $pf['table']['headers'],
          '#rows' => $pf['table']['export_rows'],
          '#empty_text' => 'Помесячный план/факт инвестиций за ' . $year . ' г. ещё не заполнен. Нажмите «Ввод» для загрузки из Excel.',
        ],
        'default_mode' => $pf['has_data'] ? 'chart' : 'table',
        'allow_mode_switch' => $pf['has_data'],
        'note' => $notes['investments.plan_fact'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'investments.plan_fact'], ['query' => $query_ctx])->toString(),
      ]);
    }

    return $build;
  }

}
