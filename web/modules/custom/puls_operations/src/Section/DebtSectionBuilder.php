<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Section;

use Drupal\Component\Utility\Html;
use Drupal\Core\Url;
use Drupal\puls_core\Section\SectionBuilderInterface;
use Drupal\puls_operations\Service\DebtDataService;
use Drupal\puls_widgets\Chart\EChartsBuilder;
use Drupal\puls_widgets\Note\ReportNoteRepository;
use Drupal\puls_widgets\Widget\DataSourceFormatter;
use Drupal\puls_widgets\Widget\WidgetCardBuilder;

/**
 * Построитель пилотного раздела «Задолженность» (/d/debt).
 */
final class DebtSectionBuilder implements SectionBuilderInterface {

  public function __construct(
    private readonly DebtDataService $debtDataService,
    private readonly EChartsBuilder $chartsBuilder,
    private readonly WidgetCardBuilder $cardBuilder,
    private readonly ReportNoteRepository $noteRepository,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getSectionId(): string {
    return 'debt';
  }

  /**
   * {@inheritdoc}
   */
  public function build(array $context): array {
    $company = $context['company'] ?? NULL;
    $period = $context['period'];
    $widgets = $context['widgets'] ?? [];
    $company_id = $company ? (int) $company->id : 0;
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $period_date = sprintf('%04d-%02d-01', $year, $month);

    $data = $this->debtDataService->getDebtDashboardData($company, $year, $month, array_keys($widgets));
    $scope = $data['scope'];
    $dates = $data['dates'];
    $kpis = $data['kpis'];

    $effective_id = $scope['effective_company'] ? (int) $scope['effective_company']->id : $company_id;
    $notes = $this->noteRepository->getNotesForSection(array_keys($widgets), $company_id, $period_date);

    $build = [
      '#attached' => [
        'library' => [
          'puls_widgets/widgets',
          'puls_operations/debt_registry',
        ],
      ],
    ];

    if (!empty($scope['delegated_from_parent']) && $scope['effective_company']) {
      $build['scope_notice'] = [
        '#markup' => '<div class="puls-context-notice">Подразделение «'
          . Html::escape((string) $company->short_name)
          . '» не ведёт обособленный баланс. Отображается консолидированная задолженность юридического лица <strong>'
          . Html::escape((string) $scope['effective_company']->name)
          . '</strong>.</div>',
      ];
    }

    // 1. Полоса ключевых KPI (base11:stat-card).
    if (isset($widgets['debt.kpi']) && $kpis !== []) {
      $build['kpis'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['grid', 'grid--4', 'puls-kpi-strip']],
        '#puls_widget_id' => 'debt.kpi',
        '#puls_widget_title' => $widgets['debt.kpi']['title'] ?? 'Ключевые метрики задолженности и кредитов',
      ];
      $build['kpis']['dz'] = [
        '#type' => 'component',
        '#component' => 'base11:stat-card',
        '#props' => [
          'label' => 'Дебиторская задолженность (внешняя)',
          'value' => $this->formatMln($kpis['dz_total']) . ' млн ₽',
          'delta' => $this->formatDeltaMln($kpis['dz_delta_start']) . ' к 01.01',
          'trend' => $this->resolveTrend($kpis['dz_delta_start']),
          'caption' => 'За месяц: ' . $this->formatDeltaMln($kpis['dz_delta_prev']) . ' млн ₽',
        ],
      ];
      $build['kpis']['kz'] = [
        '#type' => 'component',
        '#component' => 'base11:stat-card',
        '#props' => [
          'label' => 'Кредиторская задолженность (внешняя)',
          'value' => $this->formatMln($kpis['kz_total']) . ' млн ₽',
          'delta' => $this->formatDeltaMln($kpis['kz_delta_start']) . ' к 01.01',
          'trend' => $this->resolveTrend($kpis['kz_delta_start']),
          'caption' => 'За месяц: ' . $this->formatDeltaMln($kpis['kz_delta_prev']) . ' млн ₽',
        ],
      ];
      $build['kpis']['credit'] = [
        '#type' => 'component',
        '#component' => 'base11:stat-card',
        '#props' => [
          'label' => 'Банковские кредиты (внешние)',
          'value' => $this->formatMln($kpis['credit_ext_total']) . ' млн ₽',
          'delta' => $kpis['credit_ext_plan'] > 0
            ? 'Лимит: ' . $this->formatMln($kpis['credit_ext_plan']) . ' млн'
            : $this->formatDeltaMln($kpis['credit_ext_delta_start']) . ' к 01.01',
          'trend' => $this->resolveTrend($kpis['credit_ext_delta_start']),
          'caption' => 'Остаток на ' . $dates['labels']['d_end'],
        ],
      ];
      $build['kpis']['overdue'] = [
        '#type' => 'component',
        '#component' => 'base11:stat-card',
        '#props' => [
          'label' => 'Просроченная ДЗ / юристы',
          'value' => $this->formatMln($kpis['overdue_total']) . ' млн ₽',
          'delta' => $kpis['legal_amount'] > 0
            ? 'Юр. работа: ' . $this->formatMln($kpis['legal_amount']) . ' млн'
            : 'Без юр. претензий',
          'trend' => $kpis['overdue_total'] > 0 ? 'down' : 'neutral',
          'caption' => 'Просроченных документов: ' . $kpis['overdue_docs'],
        ],
      ];
    }

    // 2. Сетка аналитических виджетов.
    $build['grid'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['grid', 'grid--2', 'puls-widgets-grid']],
    ];

    $query_ctx = ['company' => $company?->code, 'month' => $month, 'year' => $year];

    if (isset($widgets['debt.debitors_dynamics'], $data['debitors'])) {
      $debitors = $data['debitors'];
      $build['grid']['debitors'] = $this->cardBuilder->build([
        'widget' => $widgets['debt.debitors_dynamics'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => 'Динамика с начала ' . ($year - 1) . ' г. и 4 контрольных среза (млн ₽)',
        'badge' => 'Срез ' . $dates['labels']['d_end'],
        'data_source' => $debitors['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildPointInTimeChart($debitors['chart'] + ['unit' => 'млн ₽']),
        'chart_height' => '290px',
        'table' => $this->buildFourDateTable($debitors['rows'], $dates, FALSE),
        'allow_mode_switch' => FALSE,
        'note' => $notes['debt.debitors_dynamics'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_operations.debt_export', ['target' => 'debitors'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['debt.creditors_dynamics'], $data['creditors'])) {
      $creditors = $data['creditors'];
      $build['grid']['creditors'] = $this->cardBuilder->build([
        'widget' => $widgets['debt.creditors_dynamics'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => 'Динамика с начала ' . ($year - 1) . ' г. и 4 контрольных среза (млн ₽)',
        'badge' => 'Срез ' . $dates['labels']['d_end'],
        'data_source' => $creditors['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildPointInTimeChart($creditors['chart'] + ['unit' => 'млн ₽']),
        'chart_height' => '290px',
        'table' => $this->buildFourDateTable($creditors['rows'], $dates, FALSE),
        'allow_mode_switch' => FALSE,
        'note' => $notes['debt.creditors_dynamics'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_operations.debt_export', ['target' => 'creditors'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['debt.credits_loans'], $data['credits_loans'])) {
      $cl = $data['credits_loans'];
      $build['grid']['credits_loans'] = $this->cardBuilder->build([
        'widget' => $widgets['debt.credits_loans'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => 'Внешние кредиты и займы по холдингу (млн ₽)',
        'badge' => 'Срез ' . $dates['labels']['d_end'],
        'data_source' => $cl['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildPointInTimeChart($cl['chart'] + ['unit' => 'млн ₽']),
        'chart_height' => '320px',
        'table' => $this->buildFourDateTable($cl['rows'], $dates, TRUE),
        'default_mode' => 'table',
        'allow_mode_switch' => TRUE,
        'note' => $notes['debt.credits_loans'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_operations.debt_export', ['target' => 'credits_loans'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['debt.credits_13pts'], $data['credits_13pts'])) {
      $pts = $data['credits_13pts'];
      $build['grid']['credits_13pts'] = $this->cardBuilder->build([
        'widget' => $widgets['debt.credits_13pts'],
        'company_id' => $effective_id,
        'period' => $period,
        'subtitle' => 'Лимитный план и фактические остатки на ' . $year . ' год (точка 31.12 = 01.01.' . ($year + 1) . ')',
        'badge' => '13 точек • ' . $year,
        'data_source' => $pts['data_source'] ?? NULL,
        'chart_config' => $this->chartsBuilder->buildPointInTimeChart($pts['chart'] + ['unit' => 'млн ₽']),
        'chart_height' => '320px',
        'table' => $this->build13PointsTable($pts['rows']),
        'default_mode' => 'chart',
        'allow_mode_switch' => TRUE,
        'note' => $notes['debt.credits_13pts'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_operations.debt_export', ['target' => 'credits_13pts'], ['query' => $query_ctx])->toString(),
      ]);
    }

    if (isset($widgets['debt.registry'], $data['registry'])) {
      $registry = $data['registry'];
      $build['grid']['registry'] = $this->cardBuilder->build([
        'widget' => $widgets['debt.registry'],
        'company_id' => $company_id,
        'period' => $period,
        'subtitle' => 'Иерархия: Контрагент → Договор → Реализация (расчёт просрочки на ' . $dates['labels']['d_end'] . ')',
        'badge' => 'Документов: ' . $registry['totals']['docs_count'],
        'data_source' => DataSourceFormatter::single('erp', 'Реестр реализаций и УПД из 1С:ERP'),
        'table' => [
          '#theme' => 'puls_debt_registry',
          '#registry' => $registry,
          '#is_group' => !empty($scope['is_group']),
          '#period_label' => $dates['labels']['d_end'],
          '#tree_key' => 'debt-registry',
        ],
        'default_mode' => 'table',
        'allow_mode_switch' => FALSE,
        'note' => $notes['debt.registry'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_operations.debt_export', ['target' => 'registry'], ['query' => $query_ctx])->toString(),
        'col_span' => 2,
      ]);
    }

    return $build;
  }

  /**
   * Рендерит финансовую матрицу по 4 датам + дельта к началу года (и опционально неоплаченные %).
   */
  private function buildFourDateTable(array $rows, array $dates, bool $with_unpaid_interest): array {
    if ($rows === []) {
      return ['#markup' => '<p class="text-muted">Данные за выбранный срез отсутствуют.</p>'];
    }

    $labels = $dates['labels'];
    $header = '<tr>'
      . '<th>Показатель / Контрагент</th>'
      . '<th class="puls-num">' . Html::escape($labels['d_prev_year_start']) . '</th>'
      . '<th class="puls-num">' . Html::escape($labels['d_yoy']) . '</th>'
      . '<th class="puls-num">' . Html::escape($labels['d_start']) . '</th>'
      . '<th class="puls-num">' . Html::escape($labels['d_end']) . '</th>'
      . '<th class="puls-num">Δ к нач. года</th>';
    if ($with_unpaid_interest) {
      $header .= '<th class="puls-num">Неопл. %</th>';
    }
    $header .= '</tr>';

    $body = '';
    foreach ($rows as $row) {
      $cls = !empty($row['is_group']) ? ' class="puls-row--group"' : '';
      $indent_cls = !empty($row['indent']) ? ' puls-cell--indent-' . (int) $row['indent'] : '';
      $delta = (float) $row['delta_start'];
      $delta_cls = $delta > 0.01 ? 'puls-delta--pos' : ($delta < -0.01 ? 'puls-delta--neg' : 'puls-delta--neutral');

      $body .= '<tr' . $cls . '>'
        . '<td class="' . trim($indent_cls) . '">' . Html::escape((string) $row['label']) . '</td>'
        . '<td class="puls-num">' . $this->formatMln((float) $row['d_prev_year_start']) . '</td>'
        . '<td class="puls-num">' . $this->formatMln((float) $row['d_yoy']) . '</td>'
        . '<td class="puls-num">' . $this->formatMln((float) $row['d_start']) . '</td>'
        . '<td class="puls-num"><strong>' . $this->formatMln((float) $row['d_end']) . '</strong></td>'
        . '<td class="puls-num ' . $delta_cls . '">' . $this->formatDeltaMln($delta) . '</td>';

      if ($with_unpaid_interest) {
        $unpaid = $row['unpaid_interest'];
        $body .= '<td class="puls-num">' . ($unpaid !== NULL ? $this->formatMln((float) $unpaid) : '—') . '</td>';
      }
      $body .= '</tr>';
    }

    return [
      '#markup' => '<div class="table-responsive"><table class="table table--compact table--striped table--hover puls-matrix-table">'
        . '<thead>' . $header . '</thead><tbody>' . $body . '</tbody></table></div>',
    ];
  }

  /**
   * Рендерит таблицу 13 контрольных дат План-факта банковских кредитов.
   */
  private function build13PointsTable(array $rows): array {
    $body = '';
    foreach ($rows as $row) {
      $plan_str = $row['plan'] !== NULL ? $this->formatMln((float) $row['plan']) : '—';
      $fact_str = $row['fact'] !== NULL ? $this->formatMln((float) $row['fact']) : '—';
      $diff_str = $row['diff'] !== NULL ? $this->formatDeltaMln((float) $row['diff']) : '—';
      $pct_str = $row['pct'] !== NULL ? number_format((float) $row['pct'], 1, ',', ' ') . '%' : '—';
      $diff_cls = 'puls-delta--neutral';
      if ($row['diff'] !== NULL) {
        // Превышение кредитного лимита подсвечивается как негативный сигнал.
        $diff_cls = $row['diff'] > 0.01 ? 'puls-delta--neg' : 'puls-delta--pos';
      }

      $body .= '<tr>'
        . '<td>' . Html::escape((string) $row['label']) . '</td>'
        . '<td class="puls-num">' . $plan_str . '</td>'
        . '<td class="puls-num"><strong>' . $fact_str . '</strong></td>'
        . '<td class="puls-num ' . $diff_cls . '">' . $diff_str . '</td>'
        . '<td class="puls-num">' . $pct_str . '</td>'
        . '</tr>';
    }

    return [
      '#markup' => '<div class="table-responsive"><table class="table table--compact table--striped table--hover puls-matrix-table">'
        . '<thead><tr><th>Дата среза</th><th class="puls-num">План (лимит), млн ₽</th><th class="puls-num">Факт, млн ₽</th><th class="puls-num">Отклонение</th><th class="puls-num">% лимита</th></tr></thead>'
        . '<tbody>' . $body . '</tbody></table></div>',
    ];
  }

  private function formatMln(float $rub): string {
    return number_format($rub / 1_000_000, 1, ',', ' ');
  }

  private function formatDeltaMln(float $rub): string {
    $val = round($rub / 1_000_000, 1);
    if (abs($val) < 0.05) {
      return '0,0';
    }
    return ($val > 0 ? '+' : '') . number_format($val, 1, ',', ' ');
  }

  private function resolveTrend(float $delta): string {
    if ($delta > 0.05) {
      return 'up';
    }
    if ($delta < -0.05) {
      return 'down';
    }
    return 'neutral';
  }

}
