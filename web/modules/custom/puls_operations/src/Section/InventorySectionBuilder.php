<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Section;

use Drupal\Core\Url;
use Drupal\puls_core\Section\SectionBuilderInterface;
use Drupal\puls_operations\Service\InventoryDataService;
use Drupal\puls_widgets\Chart\EChartsBuilder;
use Drupal\puls_widgets\Note\ReportNoteRepository;
use Drupal\puls_widgets\Widget\DataSourceFormatter;
use Drupal\puls_widgets\Widget\WidgetCardBuilder;

/**
 * Построитель раздела «Склад и запасы» (/d/inventory).
 */
final class InventorySectionBuilder implements SectionBuilderInterface {

  public function __construct(
    private readonly InventoryDataService $inventoryDataService,
    private readonly EChartsBuilder $chartsBuilder,
    private readonly WidgetCardBuilder $cardBuilder,
    private readonly ReportNoteRepository $noteRepository,
  ) {}

  public function getSectionId(): string {
    return 'inventory';
  }

  public function build(array $context): array {
    $company = $context['company'] ?? NULL;
    $period = $context['period'];
    $widgets = $context['widgets'] ?? [];
    $companyId = $company ? (int) $company->id : 0;
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $periodDate = sprintf('%04d-%02d-01', $year, $month);
    $queryCtx = ['company' => $company?->code, 'month' => $month, 'year' => $year];

    $notes = $this->noteRepository->getNotesForSection(array_keys($widgets), $companyId, $periodDate);
    $remainsReport = isset($widgets['inventory.critical_remains'])
      ? $this->inventoryDataService->getCriticalRemainsReport()
      : NULL;
    $brief = isset($widgets['inventory.remains_brief'])
      ? $this->inventoryDataService->getRemainsBriefBlock($companyId > 0 ? [$companyId] : [], $year, $month)
      : NULL;

    $build = [
      '#attached' => [
        'library' => [
          'puls_widgets/widgets',
          'puls_operations/debt_registry',
        ],
      ],
    ];

    if (isset($widgets['inventory.critical_remains']) && $remainsReport !== NULL) {
      $t = $remainsReport['totals'];
      $build['kpis'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['grid', 'grid--4', 'puls-kpi-strip']],
        '#puls_widget_id' => 'inventory.critical_remains',
        '#puls_widget_title' => 'KPI: ' . ($widgets['inventory.critical_remains']['title'] ?? 'Складские остатки'),
        'total' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Партионные остатки (ТД)',
            'value' => $remainsReport['has_data'] ? number_format($t['total_qty'], 0, ',', ' ') . ' ед.' : 'Нет данных',
            'delta' => $remainsReport['has_data'] ? 'Срез на ' . $remainsReport['snapshot_formatted'] : 'Частичный бэкап БД',
            'trend' => 'neutral',
          ],
        ],
        'expired' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Истёк срок годности',
            'value' => number_format($t['expired_qty'], 0, ',', ' ') . ' ед.',
            'delta' => 'На сумму: ' . number_format($t['expired_sum'], 0, ',', ' ') . ' ₽',
            'trend' => $t['expired_qty'] > 0 ? 'down' : 'neutral',
          ],
        ],
        'lt90' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Срок ≤ 90 дней',
            'value' => number_format($t['lt90_qty'], 0, ',', ' ') . ' ед.',
            'delta' => 'Критичная зона',
            'trend' => $t['lt90_qty'] > 0 ? 'down' : 'neutral',
          ],
        ],
        'lt180' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Срок ≤ 180 дней',
            'value' => number_format($t['lt180_qty'], 0, ',', ' ') . ' ед.',
            'delta' => 'Зона внимания',
            'trend' => 'neutral',
          ],
        ],
      ];
    }

    $build['grid'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['grid', 'grid--1', 'puls-widgets-grid']],
    ];

    if (isset($widgets['inventory.remains_brief']) && $brief !== NULL) {
      $chartConfig = $brief['has_data']
        ? $this->chartsBuilder->buildPlanFactChart([
          'labels' => $brief['labels'],
          'series' => $brief['series'],
          'unit' => 'млн ₽',
        ])
        : NULL;

      $build['grid']['remains_brief'] = $this->cardBuilder->build([
        'widget' => $widgets['inventory.remains_brief'],
        'company_id' => $companyId,
        'period' => $period,
        'subtitle' => 'Помесячная динамика остатков готовой продукции и сырья (млн ₽)',
        'data_source' => DataSourceFormatter::single('erp', 'Складские остатки ГП и сырья из 1С:ERP'),
        'chart_config' => $chartConfig,
        'chart_height' => '300px',
        'table' => [
          '#theme' => 'puls_inventory_registry',
          '#mode' => 'brief',
          '#brief' => $brief,
          '#report' => $remainsReport,
          '#tree_key' => 'inventory-brief',
        ],
        'default_mode' => $brief['has_data'] ? 'chart' : 'table',
        'allow_mode_switch' => $brief['has_data'],
        'note' => $notes['inventory.remains_brief'] ?? NULL,
        'export_xlsx_url' => $brief['has_data']
          ? Url::fromRoute('puls_operations.inventory_export', ['target' => 'brief'], ['query' => $queryCtx])->toString()
          : '',
        'col_span' => 2,
      ]);
    }

    if (isset($widgets['inventory.critical_remains']) && $remainsReport !== NULL) {
      $build['grid']['critical_remains'] = $this->cardBuilder->build([
        'widget' => $widgets['inventory.critical_remains'],
        'company_id' => $companyId,
        'period' => $period,
        'subtitle' => 'Остатки по складам и срокам годности (пороги: 90 и 180 дней)',
        'badge' => $remainsReport['has_data'] ? 'Партий: ' . $remainsReport['totals']['rows_count'] : 'Ожидается выгрузка',
        'data_source' => DataSourceFormatter::single('erp', 'Партионные остатки и сроки годности из 1С:ERP'),
        'table' => [
          '#theme' => 'puls_inventory_registry',
          '#mode' => 'critical',
          '#brief' => $brief,
          '#report' => $remainsReport,
          '#tree_key' => 'inventory-critical',
        ],
        'default_mode' => 'table',
        'allow_mode_switch' => FALSE,
        'note' => $notes['inventory.critical_remains'] ?? NULL,
        'export_xlsx_url' => $remainsReport['has_data']
          ? Url::fromRoute('puls_operations.inventory_export', ['target' => 'critical'], ['query' => $queryCtx])->toString()
          : '',
        'col_span' => 2,
      ]);
    }

    return $build;
  }

}
