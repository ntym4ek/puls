<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_core\Registry\WidgetRegistry;
use Drupal\puls_core\Service\PulsContextService;
use Drupal\puls_reports\Service\FinanceDataService;
use Drupal\puls_reports\Service\HrDataService;
use Drupal\puls_reports\Service\InvestmentsDataService;
use Drupal\puls_reports\Service\ProductionDataService;
use Drupal\puls_reports\Service\SalesDataService;
use Drupal\puls_widgets\Export\SpreadsheetExporter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

//<editor-fold defaultstate="collapsed" desc="Описание: контроллер выгрузки аналитических отчётов в Excel (.xlsx)">
// Назначение: формирует многолистовые или одиночные таблицы .xlsx для любого виджета секций
// sales, finance, production, investments и hr с проверкой доступа по белому списку.
//</editor-fold>

/**
 * Контроллер выгрузки виджетов puls_reports в XLSX.
 */
final class ReportsExportController extends ControllerBase {

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly PulsContextService $contextService,
    private readonly WidgetRegistry $widgetRegistry,
    private readonly SpreadsheetExporter $exporter,
    private readonly SalesDataService $salesData,
    private readonly FinanceDataService $financeData,
    private readonly ProductionDataService $productionData,
    private readonly InvestmentsDataService $investmentsData,
    private readonly HrDataService $hrData,
  ) {}

  /**
   * Проверяет права пользователя на выгрузку виджета.
   */
  public function access(AccountInterface $account, string $widget_id): AccessResultInterface {
    if ($this->widgetRegistry->get($widget_id) === NULL) {
      return AccessResult::forbidden()->cachePerUser();
    }
    $allowed = $this->accessManager->canAccessWidget($account, $widget_id);
    return AccessResult::allowedIf($allowed)->cachePerUser();
  }

  /**
   * Экспортирует данные виджета в формат .xlsx.
   */
  public function export(string $widget_id): Response {
    $company = $this->contextService->getActiveCompany();
    if (!$company) {
      throw new NotFoundHttpException('Предприятие не найдено.');
    }

    $period = $this->contextService->getActivePeriod($company);
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $code = (string) $company->code;

    $ah = $this->helperAhFallback($company);

    $sheet = match ($widget_id) {
      'sales.gk_ship' => $this->toSheet('Отгрузка ГК', $this->salesData->getGkShipByEnterprise($year, $month)['table']),
      'sales.ship_yoy' => $this->toSheet('Отгрузка год к году', $this->salesData->getShipYoY($company, $year)['table']),
      'sales.ship_plan_fact' => $this->toSheet('План-факт отгрузки', $this->salesData->getShipPlanFact($company, $year)['table']),
      'sales.revenue_structure' => $this->toSheet('Структура отгрузки', $this->salesData->getRevenueStructure($company, $year, $month)['table']),
      'sales.unpaid_deals' => $this->toSheet('Резервы отгрузки ERP', $this->salesData->getUnpaidDeals($company, $year)['table']),
      'sales.margin_analysis' => $this->toSheet('Наценка по клиентам', $this->salesData->getMarginAnalysis($company, $year, $month)['table']),
      'sales.margin_clients_structure' => $this->toSheet('Структура наценки (клиенты)', $this->salesData->getMarginClientsStructure($company, $year, $month)['table']),
      'sales.margin_nomenclature' => $this->toSheet('Наценка по номенклатуре', $this->salesData->getMarginNomenclatureAnalysis($company, $year, $month)['table']),
      'sales.margin_nomenclature_structure' => $this->toSheet('Структура наценки (номенкл.)', $this->salesData->getMarginNomenclatureStructure($company, $year, $month)['table']),

      'finance.gk_cash_income' => $this->toSheet('Поступление ДС ГК', $this->financeData->getGkSummaryMetric('manual.gk_cash_income', $year, $month)['table']),
      'finance.gk_result' => $this->toSheet('Финрезультат ГК', $this->financeData->getGkSummaryMetric('manual.gk_result', $year, $month)['table']),
      'finance.cash_income_yoy' => $this->toSheet('ДС год к году', $this->financeData->getCashIncomeYoY($company, $year)['table']),
      'finance.cash_income_plan_fact' => $this->toSheet('План-факт ДС', $this->financeData->getCashIncomePlanFact($company, $year)['table']),
      'finance.bdds_month' => $this->toSheet('БДДС за месяц', $this->financeData->getBudgetMatrix($company, $year, $month, 'bdds', 'month')),
      'finance.bdds_cumulative' => $this->toSheet('БДДС нарастающий', $this->financeData->getBudgetMatrix($company, $year, $month, 'bdds', 'cumulative')),
      'finance.bdr_month' => $this->toSheet('БДР за месяц', $this->financeData->getBudgetMatrix($company, $year, $month, 'bdr', 'month')),
      'finance.bdr_cumulative' => $this->toSheet('БДР нарастающий', $this->financeData->getBudgetMatrix($company, $year, $month, 'bdr', 'cumulative')),
      'finance.reg_expenses' => $this->toSheet('Расходы рег. СЗР', $this->financeData->getRegExpenses($company, $year)['table']),

      'production.daily_output' => $this->toSheet('Суточный выпуск', $this->productionData->getDailyOutput($company, $year, $month)['table']),
      'production.plan_fact' => $this->toSheet('План-факт производства', $this->productionData->getProductionPlanFact($company, $year)['table']),
      'production.by_directions' => $this->toSheet('По направлениям', $this->productionData->getProductionByDirections($ah, $year, $month)['table']),
      'production.by_clients' => $this->toSheet('По заказчикам', $this->productionData->getProductionByClients($ah, $year, $month)['table']),

      'investments.program' => $this->toSheet('Инвестпрограмма', $this->investmentsData->getProgramMatrix($company, $year, $month)['table']),
      'investments.plan_fact' => $this->toSheet('План-факт инвестиций', $this->investmentsData->getPlanFactChartData($company, $year)['table']),

      'hr.headcount_holding' => $this->toSheet('Штат по ГК', $this->hrData->getHeadcountByHolding($company, $year, $month)['table']),
      'hr.headcount_dynamics' => $this->toSheet('Динамика штата', $this->hrData->getMonthlyUnitsMetric('hr.headcount_dynamics', $company, $year, 'чел.')['table']),
      'hr.interviews' => $this->toSheet('Собеседования', $this->hrData->getMonthlyUnitsMetric('hr.interviews', $company, $year, 'шт.')['table']),
      'hr.documents_processed' => $this->toSheet('Документооборот', $this->hrData->getMonthlyUnitsMetric('hr.documents_processed', $company, $year, 'шт.')['table']),

      default => throw new NotFoundHttpException('Виджет не поддерживает экспорт.'),
    };

    $filename = sprintf('puls_%s_%s_%04d-%02d.xlsx', str_replace('.', '_', $widget_id), $code, $year, $month);
    return $this->exporter->downloadXlsx($filename, [$sheet]);
  }

  /**
   * Конвертирует табличный массив в лист SpreadsheetExporter.
   *
   * @return array{title: string, headers: array<int, string>, rows: array<int, array<string, mixed>>}
   */
  private function toSheet(string $title, array $table): array {
    return [
      'title' => $title,
      'headers' => $table['headers'] ?? [],
      'rows' => $table['export_rows'] ?? ($table['rows'] ?? []),
    ];
  }

  /**
   * Для Холдинга при экспорте производственных таблиц использует Агрохимикат.
   */
  private function helperAhFallback(object $company): object {
    if ((string) $company->code === 'gk') {
      $ah = \Drupal::service('puls_storage.company_repository')->getByCode('ah');
      if ($ah) {
        return $ah;
      }
    }
    return $company;
  }

}
