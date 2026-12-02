<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Service;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис KPI-карточек для раздела «Сводка» (/d/overview)">
// Назначение: формирует единый набор ключевых KPI-плиток (base11:stat-card) для любого контекста компании
// (от Холдинга ГК до Joy Premium) за выбранный месяц и год. Избранные графики рендерятся поверх них.
//</editor-fold>

/**
 * Сервис сводных показателей главной страницы дашборда.
 */
final class OverviewDataService {

  public function __construct(
    private readonly Connection $database,
    private readonly ReportQueryHelper $helper,
  ) {}

  /**
   * Возвращает массив KPI-карточек для текущего предприятия и периода.
   *
   * @return array<int, array<string, mixed>>
   */
  public function buildKpiCards(object $company, array $period): array {
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $code = (string) $company->code;

    $ship_series = $this->helper->getMonthlyShipSeries($company, $year);
    $ship_m = $ship_series[$month] ?? ['plan' => 0.0, 'fact' => 0.0];
    $ship_ytd = $this->helper->sumYtd($ship_series, $month);
    $ship_pct = $this->helper->calcPercent($ship_m['fact'], $ship_m['plan']);

    $cash_series = $this->helper->getMonthlyCashIncomeSeries($company, $year);
    $cash_m = $cash_series[$month] ?? ['plan' => 0.0, 'fact' => 0.0];
    $cash_ytd = $this->helper->sumYtd($cash_series, $month);
    $cash_pct = $this->helper->calcPercent($cash_m['fact'], $cash_m['plan']);

    $cards = [
      [
        'label' => 'Отгрузка за месяц',
        'value' => $this->helper->formatNumber($ship_m['fact'] / 1000000.0, 2) . ' млн ₽',
        'delta' => $ship_pct !== NULL ? 'План: ' . $this->helper->formatNumber($ship_pct, 1) . '%' : 'План: —',
        'trend' => $ship_pct === NULL ? 'neutral' : ($ship_pct >= 100 ? 'up' : 'down'),
      ],
      [
        'label' => 'Отгрузка с начала года',
        'value' => $this->helper->formatNumber($ship_ytd['fact'] / 1000000.0, 2) . ' млн ₽',
        'delta' => 'План YTD: ' . $this->helper->formatNumber($ship_ytd['plan'] / 1000000.0, 1) . ' млн ₽',
        'trend' => $ship_ytd['fact'] >= $ship_ytd['plan'] && $ship_ytd['plan'] > 0 ? 'up' : 'neutral',
      ],
      [
        'label' => 'Поступление ДС за месяц',
        'value' => $this->helper->formatNumber($cash_m['fact'] / 1000000.0, 2) . ' млн ₽',
        'delta' => $cash_pct !== NULL ? 'План: ' . $this->helper->formatNumber($cash_pct, 1) . '%' : 'План: —',
        'trend' => $cash_pct === NULL ? 'neutral' : ($cash_pct >= 100 ? 'up' : 'down'),
      ],
      [
        'label' => 'Поступление ДС с начала года',
        'value' => $this->helper->formatNumber($cash_ytd['fact'] / 1000000.0, 2) . ' млн ₽',
        'delta' => 'План YTD: ' . $this->helper->formatNumber($cash_ytd['plan'] / 1000000.0, 1) . ' млн ₽',
        'trend' => $cash_ytd['fact'] >= $cash_ytd['plan'] && $cash_ytd['plan'] > 0 ? 'up' : 'neutral',
      ],
    ];

    // Для компаний с разделом Задолженность добавляем оперативное сальдо ДЗ на конец месяца (jp пропускаем).
    if ($code !== 'jp') {
      $debt_sum = $this->fetchDebitorBalance($company, $year, $month);
      $cards[] = [
        'label' => 'Дебиторская задолженность',
        'value' => $this->helper->formatNumber($debt_sum / 1000000.0, 2) . ' млн ₽',
        'delta' => 'Срез на конец периода',
        'trend' => 'neutral',
      ];
    }

    return $cards;
  }

  /**
   * Получает агрегированное сальдо ДЗ покупателей на выбранный месяц.
   */
  private function fetchDebitorBalance(object $company, int $year, int $month): float {
    $end_date = sprintf('%04d-%02d-31', $year, $month);
    $is_gk = (string) $company->code === 'gk';
    $sub_key = 'Дебиторская задолженность (Вся)';

    $sql = $is_gk
      ? "SELECT COALESCE(SUM(m.value_money), 0)
         FROM {puls_kpi_metric} m
         INNER JOIN (
           SELECT company_id, MAX(period_date) AS max_pd
           FROM {puls_kpi_metric}
           WHERE metric_code = 'debt.debitor'
             AND record_type = 'fact'
             AND dimension_id = 1
             AND sub_key = :sub_key
             AND period_date <= :pd
           GROUP BY company_id
         ) latest ON latest.company_id = m.company_id AND latest.max_pd = m.period_date
         WHERE m.metric_code = 'debt.debitor'
           AND m.record_type = 'fact'
           AND m.dimension_id = 1
           AND m.sub_key = :sub_key"
      : "SELECT COALESCE(SUM(value_money), 0)
         FROM {puls_kpi_metric}
         WHERE metric_code = 'debt.debitor'
           AND company_id = :cid
           AND record_type = 'fact'
           AND dimension_id = 1
           AND sub_key = :sub_key
           AND period_date = (
             SELECT MAX(period_date) FROM {puls_kpi_metric}
             WHERE metric_code = 'debt.debitor'
               AND company_id = :cid
               AND record_type = 'fact'
               AND dimension_id = 1
               AND sub_key = :sub_key
               AND period_date <= :pd
           )";

    $args = $is_gk
      ? [':pd' => $end_date, ':sub_key' => $sub_key]
      : [':cid' => (int) $company->id, ':pd' => $end_date, ':sub_key' => $sub_key];
    return (float) $this->database->query($sql, $args)->fetchField();
  }

}
