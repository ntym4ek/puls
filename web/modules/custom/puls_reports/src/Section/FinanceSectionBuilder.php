<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Section;

use Drupal\Core\Url;
use Drupal\puls_core\Section\SectionBuilderInterface;
use Drupal\puls_reports\Service\FinanceDataService;
use Drupal\puls_widgets\Chart\EChartsBuilder;
use Drupal\puls_widgets\Note\ReportNoteRepository;
use Drupal\puls_widgets\Widget\WidgetCardBuilder;

//<editor-fold defaultstate="collapsed" desc="Описание: построитель раздела «Деньги и бюджеты» (/d/finance)">
// Назначение: собирает витрины ДС и бюджетов по выбранному предприятию:
//   - ГК: поступление ДС (finance.gk_cash_income) и финансовый результат (finance.gk_result) по предприятиям;
//   - предприятия: ДС год к году, ДС план-факт, 4 матричные таблицы БДДС и БДР (месяц / нарастающий);
//   - ТД: дополнительно план-факт расходов на регистрацию СЗР (finance.reg_expenses).
//</editor-fold>

/**
 * Построитель секции «Деньги и бюджеты» (/d/finance).
 */
final class FinanceSectionBuilder implements SectionBuilderInterface {

  public function __construct(
    private readonly FinanceDataService $financeData,
    private readonly EChartsBuilder $chartsBuilder,
    private readonly WidgetCardBuilder $cardBuilder,
    private readonly ReportNoteRepository $noteRepository,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getSectionId(): string {
    return 'finance';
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

    $data = $this->financeData->buildSectionData($company, $period, array_keys($widgets));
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

    foreach (['gk_cash_income' => 'finance.gk_cash_income', 'gk_result' => 'finance.gk_result'] as $key => $wid) {
      if (isset($widgets[$wid], $data[$key])) {
        $item = $data[$key];
        $build['grid'][$key] = $this->cardBuilder->build([
          'widget' => $widgets[$wid],
          'company_id' => $company_id,
          'period' => $period,
          'subtitle' => sprintf('Консолидация по предприятиям ГК с начала %d г. по месяц %02d (млн ₽)', $year, $month),
          'badge' => $item['has_data'] ? 'Холдинг ГК' : 'Нет данных',
          'data_source' => $item['data_source'] ?? NULL,
          'chart_config' => $this->chartsBuilder->buildPlanFactChart([
            'labels' => $item['labels'],
            'plan' => $item['plan'],
            'fact' => $item['fact'],
            'unit' => 'млн ₽',
            'chart_type' => 'bar',
          ]),
          'chart_height' => '310px',
          'table' => [
            '#theme' => 'puls_report_matrix_table',
            '#headers' => $item['table']['headers'],
            '#rows' => $item['table']['export_rows'],
          ],
          'allow_mode_switch' => TRUE,
          'note' => $notes[$wid] ?? NULL,
          'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => $wid], ['query' => $query_ctx])->toString(),
        ]);
      }
    }

    if (isset($widgets['finance.cash_income_yoy'], $data['cash_income_yoy'])) {
      $yoy = $data['cash_income_yoy'];
      $build['grid']['cash_income_yoy'] = $this->cardBuilder->build([
        'widget' => $widgets['finance.cash_income_yoy'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => 'Поступления ДС по месяцам (' . ($year - 2) . '–' . $year . ' гг., млн ₽)',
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
        'note' => $notes['finance.cash_income_yoy'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'finance.cash_income_yoy'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['finance.cash_income_plan_fact'], $data['cash_income_plan_fact'])) {
      $pf = $data['cash_income_plan_fact'];
      $build['grid']['cash_income_plan_fact'] = $this->cardBuilder->build([
        'widget' => $widgets['finance.cash_income_plan_fact'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => 'Помесячный план и факт поступления ДС за ' . $year . ' г. (млн ₽)',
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
        'note' => $notes['finance.cash_income_plan_fact'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'finance.cash_income_plan_fact'], ['query' => $query_ctx])->toString(),
      ]);
    }

    $matrices = [
      'bdds_month' => ['wid' => 'finance.bdds_month', 'sub' => sprintf('БДДС за %02d.%d (тыс. ₽)', $month, $year)],
      'bdds_cumulative' => ['wid' => 'finance.bdds_cumulative', 'sub' => sprintf('БДДС нарастающим итогом с 01.%d по %02d.%d (тыс. ₽)', $year, $month, $year)],
      'bdr_month' => ['wid' => 'finance.bdr_month', 'sub' => sprintf('БДР за %02d.%d (тыс. ₽)', $month, $year)],
      'bdr_cumulative' => ['wid' => 'finance.bdr_cumulative', 'sub' => sprintf('БДР нарастающим итогом с 01.%d по %02d.%d (тыс. ₽)', $year, $month, $year)],
    ];

    foreach ($matrices as $key => $cfg) {
      $wid = $cfg['wid'];
      if (!isset($widgets[$wid], $data[$key])) {
        continue;
      }
      $mat = $data[$key];
      $is_sheet = ($mat['format'] ?? 'standard') === 'sheet';
      $empty_text = str_starts_with($key, 'bdr_')
        ? 'За выбранный период строки бюджета не заполнены. Используйте кнопку «Ввод» (вставка таблицы целиком из Excel или по справочнику статей).'
        : 'За выбранный период строки бюджета не заполнены. Используйте кнопку «Ввод» (Ctrl+C → Ctrl+V из Excel).';

      $build['grid'][$key] = $this->cardBuilder->build([
        'widget' => $widgets[$wid],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => $cfg['sub'],
        'badge' => $mat['has_data'] ? 'тыс. ₽' : 'Ожидает ввода',
        'data_source' => $mat['data_source'] ?? NULL,
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $mat['headers'],
          '#rows' => $is_sheet ? $mat['rows'] : $mat['export_rows'],
          '#sticky_first_col' => $is_sheet,
          '#empty_text' => $empty_text,
        ],
        'default_mode' => 'table',
        'allow_mode_switch' => FALSE,
        'col_span' => !empty($mat['is_wide']) ? 2 : 1,
        'note' => $notes[$wid] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => $wid], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['finance.reg_expenses'], $data['reg_expenses'])) {
      $reg = $data['reg_expenses'];
      $build['grid']['reg_expenses'] = $this->cardBuilder->build([
        'widget' => $widgets['finance.reg_expenses'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => 'Расходы ТД КЧХК на государственную регистрацию СЗР за ' . $year . ' г. (млн ₽)',
        'badge' => $reg['has_data'] ? 'млн ₽' : 'Ожидает ввода',
        'data_source' => $reg['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildPlanFactChart([
          'labels' => $reg['labels'],
          'plan' => $reg['plan'],
          'fact' => $reg['fact'],
          'unit' => 'млн ₽',
        ]),
        'chart_height' => '280px',
        'table' => [
          '#theme' => 'puls_report_matrix_table',
          '#headers' => $reg['table']['headers'],
          '#rows' => $reg['table']['export_rows'],
        ],
        'allow_mode_switch' => TRUE,
        'col_span' => 2,
        'note' => $notes['finance.reg_expenses'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_reports.export_widget', ['widget_id' => 'finance.reg_expenses'], ['query' => $query_ctx])->toString(),
      ]);
    }

    return $build;
  }

}
