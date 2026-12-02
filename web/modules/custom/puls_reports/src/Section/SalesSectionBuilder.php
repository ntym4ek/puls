<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Section;

use Drupal\Core\Url;
use Drupal\puls_core\Section\SectionBuilderInterface;
use Drupal\puls_reports\Service\SalesDataService;
use Drupal\puls_widgets\Chart\EChartsBuilder;
use Drupal\puls_widgets\Note\ReportNoteRepository;
use Drupal\puls_widgets\Widget\WidgetCardBuilder;

//<editor-fold defaultstate="collapsed" desc="Описание: построитель раздела «Продажи и маржа» (/d/sales)">
// Назначение: рендерит виджеты отгрузок и маржинальности в контексте выбранной компании:
//   - ГК: сводный график отгрузки и выручки по предприятиям ГК (sales.gk_ship);
//   - предприятия / JP: сезонность YoY, план-факт, структура по видам/направлениям,
//     неоплаченные контракты (ТД) и анализ наценки по контрагентам и номенклатуре
//     (рейтинги Топ-15 и круговые структуры общей наценки для ТД, Лубрикантс, ЭВА).
//</editor-fold>

/**
 * Построитель секции «Продажи и маржа» (/d/sales).
 */
final class SalesSectionBuilder implements SectionBuilderInterface {

  public function __construct(
    private readonly SalesDataService $salesData,
    private readonly EChartsBuilder $chartsBuilder,
    private readonly WidgetCardBuilder $cardBuilder,
    private readonly ReportNoteRepository $noteRepository,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getSectionId(): string {
    return 'sales';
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

    $data = $this->salesData->buildSectionData($company, $period, array_keys($widgets));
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

    if (isset($widgets['sales.gk_ship'], $data['gk_ship'])) {
      $gk = $data['gk_ship'];
      $build['grid']['gk_ship'] = $this->cardBuilder->build([
        'widget' => $widgets['sales.gk_ship'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => sprintf('Консолидированный план и факт с начала %d г. по месяц %02d (млн ₽)', $year, $month),
        'badge' => $gk['has_data'] ? 'Холдинг ГК' : 'Нет данных',
        'data_source' => $gk['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildPlanFactChart([
          'labels' => $gk['labels'],
          'plan' => $gk['plan'],
          'fact' => $gk['fact'],
          'unit' => 'млн ₽',
          'chart_type' => 'bar',
        ]),
        'chart_height' => '320px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $gk['table']['headers'],
          '#rows' => $gk['table']['export_rows'],
        ],
        'allow_mode_switch' => TRUE,
        'col_span' => 2,
        'note' => $notes['sales.gk_ship'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'sales.gk_ship'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['sales.ship_yoy'], $data['ship_yoy'])) {
      $yoy = $data['ship_yoy'];
      $build['grid']['ship_yoy'] = $this->cardBuilder->build([
        'widget' => $widgets['sales.ship_yoy'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => 'Помесячное сравнение сезонов (' . ($year - 2) . '–' . $year . ' гг., млн ₽)',
        'data_source' => $yoy['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildYoYSeasonChart([
          'labels' => $yoy['labels'],
          'series' => $yoy['series'],
          'unit' => 'млн ₽',
        ]),
        'chart_height' => '290px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $yoy['table']['headers'],
          '#rows' => $yoy['table']['rows'],
        ],
        'allow_mode_switch' => TRUE,
        'note' => $notes['sales.ship_yoy'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'sales.ship_yoy'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['sales.ship_plan_fact'], $data['ship_plan_fact'])) {
      $pf = $data['ship_plan_fact'];
      $build['grid']['ship_plan_fact'] = $this->cardBuilder->build([
        'widget' => $widgets['sales.ship_plan_fact'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => 'Помесячный план и факт отгрузки за ' . $year . ' г. (млн ₽)',
        'data_source' => $pf['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildPlanFactChart([
          'labels' => $pf['labels'],
          'plan' => $pf['plan'],
          'fact' => $pf['fact'],
          'unit' => 'млн ₽',
        ]),
        'chart_height' => '290px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $pf['table']['headers'],
          '#rows' => $pf['table']['export_rows'],
        ],
        'allow_mode_switch' => TRUE,
        'note' => $notes['sales.ship_plan_fact'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'sales.ship_plan_fact'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['sales.revenue_structure'], $data['revenue_structure'])) {
      $str = $data['revenue_structure'];
      $build['grid']['revenue_structure'] = $this->cardBuilder->build([
        'widget' => $widgets['sales.revenue_structure'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => sprintf('Распределение выручки за период 01–%02d.%d (млн ₽)', $month, $year),
        'data_source' => $str['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildStructureChart([
          'mode' => 'donut',
          'items' => $str['items'],
          'series_name' => 'Выручка, млн ₽',
          'unit' => 'млн ₽',
        ]),
        'chart_height' => '300px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $str['table']['headers'],
          '#rows' => $str['table']['export_rows'],
        ],
        'allow_mode_switch' => TRUE,
        'note' => $notes['sales.revenue_structure'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'sales.revenue_structure'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['sales.unpaid_deals'], $data['unpaid_deals'])) {
      $deals = $data['unpaid_deals'];
      $build['grid']['unpaid_deals'] = $this->cardBuilder->build([
        'widget' => $widgets['sales.unpaid_deals'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => 'Зарезервированный объём отгрузок в 1С:ERP по месяцам (млн ₽)',
        'data_source' => $deals['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildPlanFactChart([
          'labels' => $deals['labels'],
          'plan' => $deals['plan'],
          'fact' => $deals['fact'],
          'fact_label' => 'Контракты к отгрузке',
          'plan_label' => 'Ориентир',
          'unit' => 'млн ₽',
          'chart_type' => 'bar',
        ]),
        'chart_height' => '290px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $deals['table']['headers'],
          '#rows' => $deals['table']['rows'],
        ],
        'allow_mode_switch' => TRUE,
        'note' => $notes['sales.unpaid_deals'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'sales.unpaid_deals'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['sales.margin_analysis'], $data['margin_analysis'])) {
      $margin = $data['margin_analysis'];
      $build['grid']['margin_analysis'] = $this->cardBuilder->build([
        'widget' => $widgets['sales.margin_analysis'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => sprintf('Топ-15 контрагентов по валовой прибыли за 01–%02d.%d (наценка, %%)', $month, $year),
        'data_source' => $margin['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildStructureChart([
          'mode' => 'hbar',
          'labels' => $margin['labels'],
          'values' => $margin['values'],
          'series_name' => 'Наценка',
          'unit' => '%',
        ]),
        'chart_height' => '420px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $margin['table']['headers'],
          '#rows' => $margin['table']['rows'],
        ],
        'allow_mode_switch' => TRUE,
        'col_span' => 2,
        'note' => $notes['sales.margin_analysis'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'sales.margin_analysis'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['sales.margin_clients_structure'], $data['margin_clients_structure'])) {
      $margin_pie = $data['margin_clients_structure'];
      $build['grid']['margin_clients_structure'] = $this->cardBuilder->build([
        'widget' => $widgets['sales.margin_clients_structure'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => sprintf('Структура общей наценки по контрагентам за 01–%02d.%d (млн ₽, < 1%% в «Прочие»)', $month, $year),
        'data_source' => $margin_pie['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildStructureChart([
          'mode' => 'pie',
          'items' => $margin_pie['items'],
          'series_name' => 'Наценка, млн ₽',
          'unit' => 'млн ₽',
        ]),
        'chart_height' => '420px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $margin_pie['table']['headers'],
          '#rows' => $margin_pie['table']['rows'],
        ],
        'allow_mode_switch' => TRUE,
        'col_span' => 2,
        'note' => $notes['sales.margin_clients_structure'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'sales.margin_clients_structure'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['sales.margin_nomenclature'], $data['margin_nomenclature'])) {
      $nom = $data['margin_nomenclature'];
      $build['grid']['margin_nomenclature'] = $this->cardBuilder->build([
        'widget' => $widgets['sales.margin_nomenclature'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => sprintf('Топ-15 номенклатуры по валовой прибыли за 01–%02d.%d (наценка, %%)', $month, $year),
        'data_source' => $nom['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildStructureChart([
          'mode' => 'hbar',
          'labels' => $nom['labels'],
          'values' => $nom['values'],
          'series_name' => 'Наценка',
          'unit' => '%',
        ]),
        'chart_height' => '420px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $nom['table']['headers'],
          '#rows' => $nom['table']['rows'],
        ],
        'allow_mode_switch' => TRUE,
        'col_span' => 2,
        'note' => $notes['sales.margin_nomenclature'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'sales.margin_nomenclature'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['sales.margin_nomenclature_structure'], $data['margin_nomenclature_structure'])) {
      $nom_pie = $data['margin_nomenclature_structure'];
      $build['grid']['margin_nomenclature_structure'] = $this->cardBuilder->build([
        'widget' => $widgets['sales.margin_nomenclature_structure'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => sprintf('Структура общей наценки по номенклатуре за 01–%02d.%d (млн ₽, < 1%% в «Прочие»)', $month, $year),
        'data_source' => $nom_pie['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildStructureChart([
          'mode' => 'pie',
          'items' => $nom_pie['items'],
          'series_name' => 'Наценка, млн ₽',
          'unit' => 'млн ₽',
        ]),
        'chart_height' => '420px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $nom_pie['table']['headers'],
          '#rows' => $nom_pie['table']['rows'],
        ],
        'allow_mode_switch' => TRUE,
        'col_span' => 2,
        'note' => $notes['sales.margin_nomenclature_structure'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'sales.margin_nomenclature_structure'], ['query' => $query_ctx])->toString(),
      ]);
    }

    return $build;
  }

}
