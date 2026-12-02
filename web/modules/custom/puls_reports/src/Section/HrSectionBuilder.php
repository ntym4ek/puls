<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Section;

use Drupal\Core\Url;
use Drupal\puls_core\Section\SectionBuilderInterface;
use Drupal\puls_reports\Service\HrDataService;
use Drupal\puls_widgets\Chart\EChartsBuilder;
use Drupal\puls_widgets\Note\ReportNoteRepository;
use Drupal\puls_widgets\Widget\WidgetCardBuilder;

//<editor-fold defaultstate="collapsed" desc="Описание: построитель раздела «Персонал и процессы» (/d/hr)">
// Назначение: заменяет кадровые и процессные JPG-слайды (численность по ГК и АХ,
// динамика штата, воронка собеседований и объём документооборота) на виджеты с Excel-вводом.
//</editor-fold>

/**
 * Построитель секции «Персонал и процессы» (/d/hr).
 */
final class HrSectionBuilder implements SectionBuilderInterface {

  public function __construct(
    private readonly HrDataService $hrData,
    private readonly EChartsBuilder $chartsBuilder,
    private readonly WidgetCardBuilder $cardBuilder,
    private readonly ReportNoteRepository $noteRepository,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getSectionId(): string {
    return 'hr';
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

    $data = $this->hrData->buildSectionData($company, $period, array_keys($widgets));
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

    if (isset($widgets['hr.headcount_holding'], $data['headcount_holding'])) {
      $hh = $data['headcount_holding'];
      $build['grid']['headcount_holding'] = $this->cardBuilder->build([
        'widget' => $widgets['hr.headcount_holding'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => sprintf('Среднесписочная численность по предприятиям на %02d.%d (чел.)', $month, $year),
        'badge' => $hh['has_data'] ? 'чел.' : 'Ожидает ввода',
        'data_source' => $hh['data_source'] ?? NULL,
        'chart_config' => $hh['has_data'] ? $this->chartsBuilder->buildStructureChart([
          'mode' => 'donut',
          'items' => $hh['items'],
          'series_name' => 'Численность, чел.',
          'unit' => 'чел.',
        ]) : [],
        'chart_height' => '290px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $hh['table']['headers'],
          '#rows' => $hh['table']['export_rows'],
          '#empty_text' => 'Численность по предприятиям на ' . sprintf('%02d.%d', $month, $year) . ' не внесена. Нажмите «Ввод» для загрузки из Excel.',
        ],
        'default_mode' => $hh['has_data'] ? 'chart' : 'table',
        'allow_mode_switch' => $hh['has_data'],
        'note' => $notes['hr.headcount_holding'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'hr.headcount_holding'], ['query' => $query_ctx])->toString(),
      ]);
    }

    $monthly_map = [
      'headcount_dynamics' => 'hr.headcount_dynamics',
      'interviews' => 'hr.interviews',
      'documents_processed' => 'hr.documents_processed',
    ];

    foreach ($monthly_map as $key => $wid) {
      if (!isset($widgets[$wid], $data[$key])) {
        continue;
      }
      $item = $data[$key];
      $build['grid'][$key] = $this->cardBuilder->build([
        'widget' => $widgets[$wid],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => sprintf('Помесячная динамика за %d г. (%s)', $year, $item['unit']),
        'badge' => $item['has_data'] ? $item['unit'] : 'Ожидает ввода',
        'data_source' => $item['data_source'] ?? NULL,
        'chart_config' => $item['has_data'] ? $this->chartsBuilder->buildPlanFactChart([
          'labels' => $item['labels'],
          'plan' => $item['plan'],
          'fact' => $item['fact'],
          'unit' => $item['unit'],
        ]) : [],
        'chart_height' => '290px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $item['table']['headers'],
          '#rows' => $item['table']['export_rows'],
          '#empty_text' => 'Данные за ' . $year . ' г. не заполнены. Нажмите «Ввод», чтобы вставить значения из Excel.',
        ],
        'default_mode' => $item['has_data'] ? 'chart' : 'table',
        'allow_mode_switch' => $item['has_data'],
        'note' => $notes[$wid] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => $wid], ['query' => $query_ctx])->toString(),
      ]);
    }

    return $build;
  }

}
