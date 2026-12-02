<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Section;

use Drupal\Core\Url;
use Drupal\puls_core\Section\SectionBuilderInterface;
use Drupal\puls_reports\Service\ProductionDataService;
use Drupal\puls_widgets\Chart\EChartsBuilder;
use Drupal\puls_widgets\Note\ReportNoteRepository;
use Drupal\puls_widgets\Widget\WidgetCardBuilder;

//<editor-fold defaultstate="collapsed" desc="Описание: построитель раздела «Производство» (/d/production)">
// Назначение: формирует карточки оперативного посуточного выпуска (ah/sm), помесячного
// план-факта производства, структуры по направлениям (в т.ч. ручной ввод) и заказчикам (ah/gk).
//</editor-fold>

/**
 * Построитель секции «Производство» (/d/production).
 */
final class ProductionSectionBuilder implements SectionBuilderInterface {

  public function __construct(
    private readonly ProductionDataService $productionData,
    private readonly EChartsBuilder $chartsBuilder,
    private readonly WidgetCardBuilder $cardBuilder,
    private readonly ReportNoteRepository $noteRepository,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getSectionId(): string {
    return 'production';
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

    $data = $this->productionData->buildSectionData($company, $period, array_keys($widgets));
    $target_id = (int) ($data['target_company']->id ?? $company_id);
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

    if (isset($widgets['production.daily_output'], $data['daily_output'])) {
      $daily = $data['daily_output'];
      $build['grid']['daily_output'] = $this->cardBuilder->build([
        'widget' => $widgets['production.daily_output'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => sprintf('Оперативный выпуск продукции за %02d.%d (тыс. ед.)', $month, $year),
        'badge' => $daily['has_data'] ? 'тыс. ед.' : 'Нет данных',
        'data_source' => $daily['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildPlanFactChart([
          'labels' => $daily['labels'],
          'plan' => $daily['plan'],
          'fact' => $daily['fact'],
          'unit' => 'тыс. ед.',
        ]),
        'chart_height' => '290px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $daily['table']['headers'],
          '#rows' => $daily['table']['export_rows'],
        ],
        'allow_mode_switch' => TRUE,
        'note' => $notes['production.daily_output'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'production.daily_output'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['production.plan_fact'], $data['plan_fact'])) {
      $pf = $data['plan_fact'];
      $build['grid']['plan_fact'] = $this->cardBuilder->build([
        'widget' => $widgets['production.plan_fact'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => 'Помесячный выпуск продукции за ' . $year . ' г. (тыс. ед.)',
        'badge' => $pf['has_data'] ? 'тыс. ед.' : 'Нет данных',
        'data_source' => $pf['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildPlanFactChart([
          'labels' => $pf['labels'],
          'plan' => $pf['plan'],
          'fact' => $pf['fact'],
          'unit' => 'тыс. ед.',
        ]),
        'chart_height' => '290px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $pf['table']['headers'],
          '#rows' => $pf['table']['export_rows'],
        ],
        'allow_mode_switch' => TRUE,
        'note' => $notes['production.plan_fact'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'production.plan_fact'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['production.by_directions'], $data['by_directions'])) {
      $dir = $data['by_directions'];
      $build['grid']['by_directions'] = $this->cardBuilder->build([
        'widget' => $widgets['production.by_directions'],
        'company_id' => $target_id,
        'period' => $period,
        'subtitle' => sprintf('Структура производства за 01–%02d.%d (%s)', $month, $year, $data['target_company']->short_name),
        'badge' => $dir['has_data'] ? 'тыс. ед.' : 'Нет данных',
        'data_source' => $dir['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildStructureChart([
          'mode' => 'donut',
          'items' => $dir['items'],
          'series_name' => 'Выпуск, тыс. ед.',
          'unit' => 'тыс. ед.',
        ]),
        'chart_height' => '300px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $dir['table']['headers'],
          '#rows' => $dir['table']['export_rows'],
        ],
        'allow_mode_switch' => TRUE,
        'note' => $notes['production.by_directions'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'production.by_directions'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['production.by_clients'], $data['by_clients'])) {
      $cl = $data['by_clients'];
      $build['grid']['by_clients'] = $this->cardBuilder->build([
        'widget' => $widgets['production.by_clients'],
        'company_id' => $target_id,
        'period' => $period,
        'subtitle' => sprintf('Выпуск и услуги наработки по заказчикам за 01–%02d.%d (%s, тыс. ед.)', $month, $year, $data['target_company']->short_name),
        'data_source' => $cl['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildStructureChart([
          'mode' => 'hbar',
          'labels' => $cl['labels'],
          'values' => $cl['values'],
          'series_name' => 'Факт, тыс. ед.',
          'unit' => 'тыс. ед.',
        ]),
        'chart_height' => '400px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $cl['table']['headers'],
          '#rows' => $cl['table']['export_rows'],
        ],
        'allow_mode_switch' => TRUE,
        'col_span' => 2,
        'note' => $notes['production.by_clients'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'production.by_clients'], ['query' => $query_ctx])->toString(),
      ]);
    }

    return $build;
  }

}
