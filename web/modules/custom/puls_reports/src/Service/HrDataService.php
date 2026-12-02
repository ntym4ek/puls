<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Service;

use Drupal\puls_widgets\Widget\DataSourceFormatter;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис данных раздела «Персонал и процессы» (/d/hr)">
// Назначение: заменяет legacy JPG-слайды кадровых и процессных отчётов:
//   - hr.headcount_holding: численность по всем предприятиям ГК (puls_kpi_metric по dimension_id = company_id);
//   - hr.headcount_dynamics: динамика среднесписочной численности по месяцам (ГК и Агрохимикат);
//   - hr.interviews: воронка подбора (проведено собеседований план/факт по месяцам);
//   - hr.documents_processed: документооборот (обработано документов план/факт по месяцам).
//</editor-fold>

/**
 * Сервис показателей персонала и внутренних процессов.
 */
final class HrDataService {

  public function __construct(
    private readonly ReportQueryHelper $helper,
  ) {}

  /**
   * Собирает данные по всем виджетам раздела Персонал для компании и периода.
   *
   * @param array<int, string>|null $only_widgets
   *   Необязательный фильтр ID виджетов.
   *
   * @return array<string, mixed>
   */
  public function buildSectionData(object $company, array $period, ?array $only_widgets = NULL): array {
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $code = (string) $company->code;
    $need = static fn(string $wid): bool => $only_widgets === NULL || in_array($wid, $only_widgets, TRUE);

    return [
      'company' => $company,
      'period' => $period,
      'headcount_holding' => $code === 'gk' && $need('hr.headcount_holding')
        ? $this->getHeadcountByHolding($company, $year, $month)
        : NULL,
      'headcount_dynamics' => in_array($code, ['gk', 'ah'], TRUE) && $need('hr.headcount_dynamics')
        ? $this->getMonthlyUnitsMetric('hr.headcount_dynamics', $company, $year, 'Штат, чел.')
        : NULL,
      'interviews' => $code === 'gk' && $need('hr.interviews')
        ? $this->getMonthlyUnitsMetric('hr.interviews', $company, $year, 'Собеседований, шт.')
        : NULL,
      'documents_processed' => $code === 'gk' && $need('hr.documents_processed')
        ? $this->getMonthlyUnitsMetric('hr.documents_processed', $company, $year, 'Документов, шт.')
        : NULL,
    ];
  }

  /**
   * Численность по предприятиям Холдинга на выбранный месяц (единицы: чел.).
   *
   * @return array<string, mixed>
   */
  public function getHeadcountByHolding(object $gk_company, int $year, int $month): array {
    $items = [];
    $labels = [];
    $plan = [];
    $fact = [];
    foreach ($this->helper->getHoldingEnterprises() as $ent) {
      $series = $this->helper->getKpiMonthlySeries(
        'hr.headcount_holding',
        (int) $gk_company->id,
        $year,
        'value_units',
        (int) $ent->id,
        'company',
      );
      $p = round((float) ($series[$month]['plan'] ?? 0.0), 0);
      $f = round((float) ($series[$month]['fact'] ?? 0.0), 0);
      if ($p > 0 || $f > 0) {
        $labels[] = (string) $ent->short_name;
        $plan[] = $p;
        $fact[] = $f;
        $items[] = ['name' => (string) $ent->short_name, 'value' => $f > 0 ? $f : $p];
      }
    }

    return [
      'items' => $items,
      'has_data' => $items !== [],
      'data_source' => DataSourceFormatter::single('manual', 'Ручной ввод / загрузка из Excel'),
      'table' => $this->helper->buildPlanFactTable($labels, $plan, $fact, 'Предприятие', 'чел.', 0),
    ];
  }

  /**
   * Помесячная статистика численности / собеседований / документооборота.
   *
   * @return array<string, mixed>
   */
  public function getMonthlyUnitsMetric(string $metric_code, object $company, int $year, string $unit_label): array {
    $months = $this->helper->getMonthLabels()['short'];
    $raw = $this->helper->getKpiMonthlySeries($metric_code, (int) $company->id, $year, 'value_units');
    $scaled = $this->helper->toScaledPair($raw, 1.0, 0);

    return [
      'labels' => $months,
      'plan' => $scaled['plan'],
      'fact' => $scaled['fact'],
      'unit' => str_contains($unit_label, 'чел') ? 'чел.' : 'шт.',
      'has_data' => $this->helper->hasNonZeroValues($scaled['plan'], $scaled['fact']),
      'data_source' => DataSourceFormatter::single('manual', 'Ручной ввод / загрузка из Excel'),
      'table' => $this->helper->buildPlanFactTable($months, $scaled['plan'], $scaled['fact'], 'Месяц', str_contains($unit_label, 'чел') ? 'чел.' : 'шт.', 0),
    ];
  }

}
