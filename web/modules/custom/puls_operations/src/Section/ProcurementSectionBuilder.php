<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Section;

use Drupal\Core\Url;
use Drupal\puls_core\Section\SectionBuilderInterface;
use Drupal\puls_operations\Service\ProcurementDataService;
use Drupal\puls_widgets\Chart\EChartsBuilder;
use Drupal\puls_widgets\Note\ReportNoteRepository;
use Drupal\puls_widgets\Widget\DataSourceFormatter;
use Drupal\puls_widgets\Widget\WidgetCardBuilder;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Построитель раздела «Закупки и ВЭД» (/d/procurement).
 */
final class ProcurementSectionBuilder implements SectionBuilderInterface {

  public function __construct(
    private readonly ProcurementDataService $procurementDataService,
    private readonly EChartsBuilder $chartsBuilder,
    private readonly WidgetCardBuilder $cardBuilder,
    private readonly ReportNoteRepository $noteRepository,
    private readonly RequestStack $requestStack,
  ) {}

  public function getSectionId(): string {
    return 'procurement';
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
    $nomParam = $request ? (int) $request->query->get('nom_id', 0) : 0;
    $currency = $request ? strtoupper(trim((string) $request->query->get('currency', 'RUB'))) : 'RUB';
    if (!in_array($currency, ['RUB', 'CNY', 'USD'], TRUE)) {
      $currency = 'RUB';
    }

    $analysis = $this->procurementDataService->getPriceAnalysis($nomParam > 0 ? $nomParam : NULL, $currency);
    $notes = $this->noteRepository->getNotesForSection(array_keys($widgets), $companyId, $periodDate);

    $build = [
      '#attached' => [
        'library' => [
          'puls_widgets/widgets',
          'puls_operations/debt_registry',
        ],
      ],
    ];

    if (isset($widgets['procurement.china_prices']) && $analysis['has_data']) {
      $k = $analysis['kpis'];
      $r = $analysis['today_rates'];
      $rateDateFmt = date('d.m.Y', strtotime($r['actual_date']));
      $cnyRate = $r['rates']['CNY'] ?? 0.0;
      $usdRate = $r['rates']['USD'] ?? 0.0;
      $diffToday = $k['today_price'] - $k['last_fact_price'];

      $build['kpis'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['grid', 'grid--4', 'puls-kpi-strip']],
        '#puls_widget_id' => 'procurement.china_prices',
        '#puls_widget_title' => 'KPI: ' . ($widgets['procurement.china_prices']['title'] ?? 'Цены производителей КНР'),
        'last' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Последняя цена (' . $k['last_fact_date'] . ')',
            'value' => number_format($k['last_fact_price'], 2, ',', ' ') . ' ' . $currency,
            'delta' => 'Поставщиков/дат: ' . $k['records_count'],
            'trend' => 'neutral',
          ],
        ],
        'today' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Расчёт на сегодня',
            'value' => number_format($k['today_price'], 2, ',', ' ') . ' ' . $currency,
            'delta' => ($diffToday >= 0 ? '+' : '') . number_format($diffToday, 2, ',', ' ') . ' ' . $currency . ' к посл. замерам',
            'trend' => $diffToday > 0.01 ? 'down' : ($diffToday < -0.01 ? 'up' : 'neutral'),
          ],
        ],
        'range' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Коридор цен (мин / макс)',
            'value' => number_format($k['min_price'], 2, ',', ' ') . ' – ' . number_format($k['max_price'], 2, ',', ' '),
            'delta' => 'Ед. изм.: ' . $currency . ' с НДС 20%',
            'trend' => 'neutral',
          ],
        ],
        'rates' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Курсы валют (' . $rateDateFmt . ')',
            'value' => number_format($cnyRate, 2, ',', ' ') . ' ₽/CNY',
            'delta' => number_format($usdRate, 2, ',', ' ') . ' ₽/USD' . ($r['from_cbr'] ? ' • ЦБ РФ' : ($r['is_fallback'] ? ' • кэш БД' : '')),
            'trend' => 'neutral',
          ],
        ],
      ];
    }

    $build['grid'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['grid', 'grid--1', 'puls-widgets-grid']],
    ];

    if (isset($widgets['procurement.china_prices'])) {
      $selNomId = $analysis['selected_nom']['id'] ?? 0;
      $queryExport = [
        'company' => $company?->code,
        'month' => $month,
        'year' => $year,
        'nom_id' => $selNomId,
        'currency' => $currency,
      ];

      $chartConfig = $analysis['has_data']
        ? $this->chartsBuilder->buildPointInTimeChart($analysis['chart'])
        : NULL;

      $build['grid']['china_prices'] = $this->cardBuilder->build([
        'widget' => $widgets['procurement.china_prices'],
        'company_id' => $companyId,
        'period' => $period,
        'subtitle' => $analysis['selected_nom']
          ? $analysis['selected_nom']['name'] . ' (с доставкой, пошлиной и НДС 20% в ' . $currency . ')'
          : 'Цены производителей Китая и расчёт логистики',
        'badge' => $analysis['has_data'] ? 'Замеров: ' . $analysis['kpis']['records_count'] : 'Нет данных',
        'data_source' => DataSourceFormatter::combined([
          ['role' => 'Цены КНР', 'codes' => ['erp']],
          ['role' => 'Курсы валют', 'codes' => ['cbr']],
        ]),
        'chart_config' => $chartConfig,
        'chart_height' => '320px',
        'table' => [
          '#theme' => 'puls_procurement_prices',
          '#analysis' => $analysis,
          '#company_code' => (string) ($company?->code ?? 'td'),
          '#month' => $month,
          '#year' => $year,
        ],
        'default_mode' => 'chart',
        'allow_mode_switch' => $analysis['has_data'],
        'note' => $notes['procurement.china_prices'] ?? NULL,
        'export_xlsx_url' => $analysis['has_data']
          ? Url::fromRoute('puls_operations.procurement_export', [], ['query' => $queryExport])->toString()
          : '',
        'col_span' => 2,
      ]);
    }

    return $build;
  }

}
