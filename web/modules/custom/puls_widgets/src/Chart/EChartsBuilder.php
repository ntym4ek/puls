<?php

declare(strict_types=1);

namespace Drupal\puls_widgets\Chart;

/**
 * Построитель конфигураций Apache ECharts для универсальных архетипов виджетов.
 */
final class EChartsBuilder {

  private const SERIES_TOKENS = [
    'var(--chart-series-1)',
    'var(--chart-series-2)',
    'var(--chart-series-3)',
    'var(--chart-series-4)',
    'var(--chart-series-5)',
    'var(--chart-series-6)',
    'var(--chart-series-7)',
    'var(--chart-series-8)',
  ];

  /**
   * План-факт по месяцам / точкам: столбцы факта + плановый ориентир или двойные столбцы.
   */
  public function buildPlanFactChart(array $spec): array {
    $labels = array_values($spec['labels'] ?? []);
    $unit = (string) ($spec['unit'] ?? 'млн ₽');
    $plan_label = (string) ($spec['plan_label'] ?? 'План');
    $fact_label = (string) ($spec['fact_label'] ?? 'Факт');
    $chart_type = (string) ($spec['chart_type'] ?? 'bar_line');

    $plan = array_values($spec['plan'] ?? []);
    $fact = array_values($spec['fact'] ?? []);
    $forecast = isset($spec['forecast']) ? array_values($spec['forecast']) : NULL;

    $series = [];
    if ($chart_type === 'bar') {
      $series[] = [
        'name' => $plan_label,
        'type' => 'bar',
        'data' => $plan,
        'barMaxWidth' => 22,
        'itemStyle' => [
          'color' => 'var(--chart-series-2)',
          'borderRadius' => [4, 4, 0, 0],
        ],
      ];
      $series[] = [
        'name' => $fact_label,
        'type' => 'bar',
        'data' => $fact,
        'barMaxWidth' => 22,
        'itemStyle' => [
          'color' => 'var(--chart-series-1)',
          'borderRadius' => [4, 4, 0, 0],
        ],
      ];
    }
    else {
      $series[] = [
        'name' => $fact_label,
        'type' => $chart_type === 'line' ? 'line' : 'bar',
        'data' => $fact,
        'barMaxWidth' => 26,
        'smooth' => TRUE,
        'itemStyle' => [
          'color' => 'var(--chart-series-1)',
          'borderRadius' => $chart_type === 'line' ? 0 : [4, 4, 0, 0],
        ],
      ];
      $series[] = [
        'name' => $plan_label,
        'type' => 'line',
        'data' => $plan,
        'smooth' => FALSE,
        'symbol' => 'circle',
        'symbolSize' => 6,
        'lineStyle' => [
          'color' => 'var(--chart-series-4)',
          'width' => 2,
          'type' => 'dashed',
        ],
        'itemStyle' => ['color' => 'var(--chart-series-4)'],
      ];
    }

    if ($forecast !== NULL) {
      $series[] = [
        'name' => (string) ($spec['forecast_label'] ?? 'Прогноз'),
        'type' => 'line',
        'data' => $forecast,
        'symbol' => 'diamond',
        'symbolSize' => 7,
        'lineStyle' => [
          'color' => 'var(--chart-series-7)',
          'width' => 2,
          'type' => 'dotted',
        ],
        'itemStyle' => ['color' => 'var(--chart-series-7)'],
      ];
    }

    return $this->baseCartesianOption($labels, $series, $unit);
  }

  /**
   * Сравнение сезонов год-к-году (многорядный линейный график).
   */
  public function buildYoYSeasonChart(array $spec): array {
    $labels = array_values($spec['labels'] ?? []);
    $unit = (string) ($spec['unit'] ?? 'млн ₽');
    $input_series = $spec['series'] ?? [];

    $series = [];
    foreach (array_values($input_series) as $idx => $item) {
      $color = $item['color'] ?? self::SERIES_TOKENS[$idx % count(self::SERIES_TOKENS)];
      $is_primary = !empty($item['primary']) || $idx === 0;
      $series[] = [
        'name' => (string) ($item['name'] ?? ('Сезон ' . ($idx + 1))),
        'type' => 'line',
        'data' => array_values($item['data'] ?? []),
        'smooth' => TRUE,
        'symbol' => 'circle',
        'symbolSize' => $is_primary ? 7 : 5,
        'lineStyle' => [
          'color' => $color,
          'width' => $item['width'] ?? ($is_primary ? 3 : 2),
          'type' => !empty($item['dashed']) ? 'dashed' : 'solid',
        ],
        'itemStyle' => ['color' => $color],
      ];
    }

    return $this->baseCartesianOption($labels, $series, $unit);
  }

  /**
   * Структурный график (кольцевая диаграмма или горизонтальный рейтинг).
   */
  public function buildStructureChart(array $spec): array {
    $mode = (string) ($spec['mode'] ?? 'donut');
    $unit = (string) ($spec['unit'] ?? 'млн ₽');

    if ($mode === 'hbar') {
      $labels = array_values($spec['labels'] ?? []);
      $values = array_values($spec['values'] ?? []);
      return [
        'tooltip' => [
          'trigger' => 'axis',
          'axisPointer' => ['type' => 'shadow'],
        ],
        'grid' => [
          'left' => 12,
          'right' => 24,
          'top' => 16,
          'bottom' => 16,
          'containLabel' => TRUE,
        ],
        'xAxis' => [
          'type' => 'value',
          'axisLabel' => [
            'color' => 'var(--chart-axis-color)',
            'formatter' => $unit !== '' ? '{value} ' . $unit : '{value}',
          ],
          'splitLine' => [
            'lineStyle' => ['color' => 'var(--chart-grid-color)'],
          ],
        ],
        'yAxis' => [
          'type' => 'category',
          'inverse' => TRUE,
          'data' => $labels,
          'axisLabel' => [
            'color' => 'var(--text-color)',
            'width' => 280,
            'overflow' => 'break',
            'lineHeight' => 15,
          ],
          'axisLine' => ['lineStyle' => ['color' => 'var(--chart-grid-color)']],
        ],
        'series' => [
          [
            'name' => (string) ($spec['series_name'] ?? 'Значение'),
            'type' => 'bar',
            'data' => $values,
            'barMaxWidth' => 20,
            'itemStyle' => [
              'color' => 'var(--chart-series-1)',
              'borderRadius' => [0, 4, 4, 0],
            ],
          ],
        ],
      ];
    }

    $items = [];
    foreach (array_values($spec['items'] ?? []) as $idx => $item) {
      $entry = [
        'name' => (string) ($item['name'] ?? ''),
        'value' => $item['value'] ?? 0,
        'itemStyle' => [
          'color' => $item['color'] ?? self::SERIES_TOKENS[$idx % count(self::SERIES_TOKENS)],
        ],
      ];
      if (!empty($item['tooltip']) && is_array($item['tooltip'])) {
        $entry['tooltip'] = $item['tooltip'];
      }
      $items[] = $entry;
    }

    $tooltip = [
      'trigger' => 'item',
      'confine' => TRUE,
    ];
    if ($unit !== '') {
      $tooltip['formatter'] = '{a}<br/>{b}: <b>{c} ' . $unit . '</b> ({d}%)';
    }

    $label = [
      'color' => 'var(--text-color)',
      'formatter' => '{b}: {d}%',
    ];
    if ($mode === 'pie') {
      $label['width'] = 180;
      $label['overflow'] = 'truncate';
    }

    return [
      'tooltip' => $tooltip,
      'legend' => [
        'bottom' => 0,
        'type' => 'scroll',
        'textStyle' => ['color' => 'var(--text-color)'],
      ],
      'series' => [
        [
          'name' => (string) ($spec['series_name'] ?? 'Структура'),
          'type' => 'pie',
          'radius' => $mode === 'pie' ? '66%' : ['46%', '72%'],
          'center' => ['50%', '44%'],
          'avoidLabelOverlap' => TRUE,
          'itemStyle' => [
            'borderColor' => 'var(--surface-card)',
            'borderWidth' => 2,
          ],
          'label' => $label,
          'data' => $items,
        ],
      ],
    ];
  }

  /**
   * Срезы на даты (13 точек по кредитам, динамика остатков ДЗ и КЗ).
   */
  public function buildPointInTimeChart(array $spec): array {
    $labels = array_values($spec['labels'] ?? []);
    $unit = (string) ($spec['unit'] ?? 'млн ₽');
    $input_series = $spec['series'] ?? [];

    $series = [];
    foreach (array_values($input_series) as $idx => $item) {
      $color = $item['color'] ?? self::SERIES_TOKENS[$idx % count(self::SERIES_TOKENS)];
      $type = (string) ($item['type'] ?? 'line');
      $entry = [
        'name' => (string) ($item['name'] ?? ('Показатель ' . ($idx + 1))),
        'type' => $type,
        'data' => array_values($item['data'] ?? []),
        'itemStyle' => ['color' => $color],
      ];

      if ($type === 'line') {
        $entry['smooth'] = $item['smooth'] ?? FALSE;
        $entry['symbol'] = 'circle';
        $entry['symbolSize'] = $item['symbolSize'] ?? 6;
        $entry['showSymbol'] = $item['showSymbol'] ?? TRUE;
        $entry['connectNulls'] = FALSE;
        $entry['lineStyle'] = [
          'color' => $color,
          'width' => $item['width'] ?? 2.5,
          'type' => !empty($item['dashed']) ? 'dashed' : 'solid',
        ];
        if (!empty($item['area'])) {
          $entry['areaStyle'] = ['opacity' => 0.12];
        }
      }
      else {
        $entry['barMaxWidth'] = 24;
        if (!empty($item['stack'])) {
          $entry['stack'] = (string) $item['stack'];
        }
        $entry['itemStyle']['borderRadius'] = [3, 3, 0, 0];
      }

      $series[] = $entry;
    }

    return $this->baseCartesianOption($labels, $series, $unit);
  }

  /**
   * Базовая декартова конфигурация осей, сетки, легенды и подсказок.
   */
  private function baseCartesianOption(array $labels, array $series, string $unit): array {
    $count = count($labels);
    $rotate = $count > 10 ? 30 : 0;

    return [
      'tooltip' => [
        'trigger' => 'axis',
        'axisPointer' => ['type' => 'shadow'],
      ],
      'legend' => [
        'top' => 0,
        'type' => 'scroll',
        'textStyle' => ['color' => 'var(--text-color)'],
      ],
      'grid' => [
        'top' => 38,
        'left' => 10,
        'right' => 14,
        'bottom' => $rotate > 0 ? 12 : 8,
        'containLabel' => TRUE,
      ],
      'xAxis' => [
        'type' => 'category',
        'data' => $labels,
        'axisLabel' => [
          'color' => 'var(--chart-axis-color)',
          'rotate' => $rotate,
          'interval' => $count > 14 ? 'auto' : 0,
        ],
        'axisLine' => ['lineStyle' => ['color' => 'var(--chart-grid-color)']],
      ],
      'yAxis' => [
        'type' => 'value',
        'axisLabel' => [
          'color' => 'var(--chart-axis-color)',
          'formatter' => $unit !== '' ? '{value} ' . $unit : '{value}',
        ],
        'splitLine' => ['lineStyle' => ['color' => 'var(--chart-grid-color)']],
      ],
      'series' => $series,
    ];
  }

}
