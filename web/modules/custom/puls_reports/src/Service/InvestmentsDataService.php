<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Service;

use Drupal\Core\Database\Connection;
use Drupal\puls_widgets\Widget\DataSourceFormatter;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис данных раздела «Инвестиции» (/d/investments)">
// Назначение: заменяет legacy JPG-слайды инвестиционной программы Холдинга на структурированные витрины
// (investments.program — таблица направлений инвестирования; investments.plan_fact — помесячный график план/факта)
// поверх puls_kpi_metric и модального Excel-редактора.
//</editor-fold>

/**
 * Сервис данных инвестиционной программы.
 */
final class InvestmentsDataService {

  /**
   * Типовые направления инвестиционной программы Холдинга (dimensions 1..5).
   *
   * @var array<int, string>
   */
  public const PROJECTS = [
    1 => 'Модернизация производственных линий',
    2 => 'Новое оборудование и КИПиА',
    3 => 'Реконструкция складских комплексов',
    4 => 'Экология и промышленная безопасность',
    5 => 'ИТ-инфраструктура и автоматизация',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly ReportQueryHelper $helper,
  ) {}

  /**
   * Собирает данные раздела Инвестиции.
   *
   * @param array<int, string>|null $only_widgets
   *   Необязательный фильтр ID виджетов.
   *
   * @return array<string, mixed>
   */
  public function buildSectionData(object $company, array $period, ?array $only_widgets = NULL): array {
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $need = static fn(string $wid): bool => $only_widgets === NULL || in_array($wid, $only_widgets, TRUE);

    return [
      'company' => $company,
      'period' => $period,
      'program' => $need('investments.program') ? $this->getProgramMatrix($company, $year, $month) : NULL,
      'plan_fact' => $need('investments.plan_fact') ? $this->getPlanFactChartData($company, $year) : NULL,
    ];
  }

  /**
   * Годовая инвестиционная программа (матрица по направлениям за период 1..month).
   *
   * @return array<string, mixed>
   */
  public function getProgramMatrix(object $company, int $year, int $month): array {
    $from = sprintf('%04d-01-01', $year);
    $to = sprintf('%04d-%02d-01', $year, $month);

    $rows = $this->database->query(
      "SELECT dimension_id, record_type,
              SUM(value_money) AS sum_val,
              SUM(CASE WHEN period_date = :pd THEN value_money ELSE 0 END) AS month_val
       FROM {puls_kpi_metric}
       WHERE metric_code = 'investments.program'
         AND company_id = :cid
         AND period_date BETWEEN :d_from AND :d_to
         AND record_type IN ('plan', 'fact')
       GROUP BY dimension_id, record_type",
      [':cid' => (int) $company->id, ':d_from' => $from, ':d_to' => $to, ':pd' => $to],
    )->fetchAll();

    $by_dim = [];
    foreach ($rows as $r) {
      $did = (int) $r->dimension_id;
      $rt = (string) $r->record_type;
      $by_dim[$did][$rt] = (float) $r->sum_val;
    }

    $labels = [];
    $plan = [];
    $fact = [];
    foreach (self::PROJECTS as $did => $title) {
      $p = round(((float) ($by_dim[$did]['plan'] ?? 0.0)) / 1000000.0, 2);
      $f = round(((float) ($by_dim[$did]['fact'] ?? 0.0)) / 1000000.0, 2);
      if ($p > 0 || $f > 0) {
        $labels[] = $title;
        $plan[] = $p;
        $fact[] = $f;
      }
    }

    // Если таблица пустая — не подставляем фиктивные числа; вернём пустую структуру для empty-state.
    if ($labels === []) {
      return [
        'has_data' => FALSE,
        'data_source' => DataSourceFormatter::single('manual', 'Ручной ввод / загрузка из Excel'),
        'table' => [
          'headers' => ['Направление инвестиций', 'План, млн ₽', 'Факт, млн ₽', 'Откл., млн ₽', 'Вып., %'],
          'rows' => [],
          'export_rows' => [],
        ],
      ];
    }

    return [
      'has_data' => TRUE,
      'data_source' => DataSourceFormatter::single('manual', 'Ручной ввод / загрузка из Excel'),
      'table' => $this->helper->buildPlanFactTable($labels, $plan, $fact, 'Направление инвестиций', 'млн ₽'),
    ];
  }

  /**
   * Помесячный план-факт выполнения инвестиционной программы.
   *
   * @return array<string, mixed>
   */
  public function getPlanFactChartData(object $company, int $year): array {
    $months = $this->helper->getMonthLabels()['short'];
    $raw = $this->helper->getKpiMonthlySeries('investments.plan_fact', (int) $company->id, $year);
    $scaled = $this->helper->toScaledPair($raw, 1000000.0, 2);

    return [
      'labels' => $months,
      'plan' => $scaled['plan'],
      'fact' => $scaled['fact'],
      'has_data' => $this->helper->hasNonZeroValues($scaled['plan'], $scaled['fact']),
      'data_source' => DataSourceFormatter::single('manual', 'Ручной ввод / загрузка из Excel'),
      'table' => $this->helper->buildPlanFactTable($months, $scaled['plan'], $scaled['fact'], 'Месяц', 'млн ₽'),
    ];
  }

}
