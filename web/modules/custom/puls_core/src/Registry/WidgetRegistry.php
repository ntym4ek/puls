<?php

declare(strict_types=1);

namespace Drupal\puls_core\Registry;

use Drupal\Core\Extension\ModuleHandlerInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: реестр виджетов и пресетов прав доступа">
// Назначение: централизованный каталог всех графиков и таблиц портала с привязкой к секциям,
// применимым кодам компаний, флагами редактируемости и конфиденциальности (для матрицы прав).
//</editor-fold>

/**
 * Реестр виджетов (графиков и таблиц) портала Puls.
 */
final class WidgetRegistry {

  /**
   * Внутризапросный кэш определений виджетов.
   *
   * @var array<string, array<string, mixed>>|null
   */
  private ?array $widgetsCache = NULL;

  public function __construct(
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Возвращает все зарегистрированные виджеты портала.
   *
   * @return array<string, array<string, mixed>>
   */
  public function getAll(): array {
    if ($this->widgetsCache === NULL) {
      $widgets = [
        // --- Сводка ---------------------------------------------------------
        'overview.kpi_summary' => [
          'id' => 'overview.kpi_summary',
          'section' => 'overview',
          'title' => 'Сводные KPI-карточки периода',
          'archetype' => 'stat_row',
          'company_codes' => [],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 10,
        ],
        'overview.favorites' => [
          'id' => 'overview.favorites',
          'section' => 'overview',
          'title' => 'Избранные графики',
          'archetype' => 'favorites_grid',
          'company_codes' => [],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 20,
        ],

        // --- Инвестиции -----------------------------------------------------
        'investments.program' => [
          'id' => 'investments.program',
          'section' => 'investments',
          'title' => 'Инвестиционная программа на год',
          'archetype' => 'FinancialMatrixTable',
          'company_codes' => ['gk'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 10,
        ],
        'investments.plan_fact' => [
          'id' => 'investments.plan_fact',
          'section' => 'investments',
          'title' => 'План/факт выполнения инвестиционной программы',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['gk'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 20,
        ],

        // --- Продажи и маржа ------------------------------------------------
        'sales.gk_ship' => [
          'id' => 'sales.gk_ship',
          'section' => 'sales',
          'title' => 'Отгрузка и выручка по предприятиям ГК',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['gk'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 5,
        ],
        'sales.ship_yoy' => [
          'id' => 'sales.ship_yoy',
          'section' => 'sales',
          'title' => 'Отгрузка год к году за период',
          'archetype' => 'YoYSeasonChart',
          'company_codes' => ['td', 'ah', 'sm', 'st', 'jp', 'lb', 'ev'],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 10,
        ],
        'sales.ship_plan_fact' => [
          'id' => 'sales.ship_plan_fact',
          'section' => 'sales',
          'title' => 'План-факт отгрузки продукции',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['td', 'ah', 'sm', 'st', 'jp', 'lb', 'ev'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 20,
        ],
        'sales.revenue_structure' => [
          'id' => 'sales.revenue_structure',
          'section' => 'sales',
          'title' => 'Структура отгрузки по видам и направлениям',
          'archetype' => 'StructureChart',
          'company_codes' => ['td', 'ah', 'sm', 'st', 'lb', 'ev'],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 30,
        ],
        'sales.unpaid_deals' => [
          'id' => 'sales.unpaid_deals',
          'section' => 'sales',
          'title' => 'Неоплаченные контракты и резервы отгрузки (ERP)',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['td'],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 40,
        ],
        'sales.margin_analysis' => [
          'id' => 'sales.margin_analysis',
          'section' => 'sales',
          'title' => 'Наценка по контрагентам',
          'archetype' => 'StructureChart',
          'company_codes' => ['lb', 'ev', 'td'],
          'editable' => FALSE,
          'sensitive' => TRUE,
          'weight' => 50,
        ],
        'sales.margin_clients_structure' => [
          'id' => 'sales.margin_clients_structure',
          'section' => 'sales',
          'title' => 'Структура наценки по контрагентам',
          'archetype' => 'StructureChart',
          'company_codes' => ['lb', 'ev', 'td'],
          'editable' => FALSE,
          'sensitive' => TRUE,
          'weight' => 55,
        ],
        'sales.margin_nomenclature' => [
          'id' => 'sales.margin_nomenclature',
          'section' => 'sales',
          'title' => 'Наценка по номенклатуре',
          'archetype' => 'StructureChart',
          'company_codes' => ['lb', 'ev', 'td'],
          'editable' => FALSE,
          'sensitive' => TRUE,
          'weight' => 60,
        ],
        'sales.margin_nomenclature_structure' => [
          'id' => 'sales.margin_nomenclature_structure',
          'section' => 'sales',
          'title' => 'Структура наценки по номенклатуре',
          'archetype' => 'StructureChart',
          'company_codes' => ['lb', 'ev', 'td'],
          'editable' => FALSE,
          'sensitive' => TRUE,
          'weight' => 65,
        ],

        // --- Задолженность (Пилот UI/UX) ------------------------------------
        'debt.kpi' => [
          'id' => 'debt.kpi',
          'section' => 'debt',
          'title' => 'Ключевые метрики задолженности и кредитов',
          'archetype' => 'stat_row',
          'company_codes' => ['gk', 'td', 'ah', 'sm', 'st', 'lb', 'ev'],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 10,
        ],
        'debt.debitors_dynamics' => [
          'id' => 'debt.debitors_dynamics',
          'section' => 'debt',
          'title' => 'Динамика дебиторской задолженности покупателей',
          'archetype' => 'FinancialMatrixTable',
          'company_codes' => ['gk', 'td', 'ah', 'sm', 'st', 'lb', 'ev'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 20,
        ],
        'debt.creditors_dynamics' => [
          'id' => 'debt.creditors_dynamics',
          'section' => 'debt',
          'title' => 'Динамика кредиторской задолженности',
          'archetype' => 'FinancialMatrixTable',
          'company_codes' => ['gk', 'td', 'ah', 'sm', 'st', 'lb', 'ev'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 30,
        ],
        'debt.credits_loans' => [
          'id' => 'debt.credits_loans',
          'section' => 'debt',
          'title' => 'Кредиты и внутренние займы',
          'archetype' => 'FinancialMatrixTable',
          'company_codes' => ['gk', 'td', 'ah', 'sm', 'st', 'lb', 'ev'],
          'editable' => TRUE,
          'sensitive' => TRUE,
          'weight' => 40,
        ],
        'debt.credits_13pts' => [
          'id' => 'debt.credits_13pts',
          'section' => 'debt',
          'title' => 'План-факт по банковским кредитам (13 точек)',
          'archetype' => 'PointInTimeChart',
          'company_codes' => ['gk', 'td'],
          'editable' => TRUE,
          'sensitive' => TRUE,
          'weight' => 50,
        ],
        'debt.registry' => [
          'id' => 'debt.registry',
          'section' => 'debt',
          'title' => 'Реестр дебиторской задолженности по договорам и УПД',
          'archetype' => 'TreeRegistryTable',
          'company_codes' => ['gk', 'td', 'ah', 'sm', 'st', 'lb', 'ev'],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 60,
        ],

        // --- Деньги и бюджеты -----------------------------------------------
        'finance.gk_cash_income' => [
          'id' => 'finance.gk_cash_income',
          'section' => 'finance',
          'title' => 'Поступление ДС по предприятиям ГК',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['gk'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 5,
        ],
        'finance.gk_result' => [
          'id' => 'finance.gk_result',
          'section' => 'finance',
          'title' => 'Финансовый результат по предприятиям ГК',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['gk'],
          'editable' => TRUE,
          'sensitive' => TRUE,
          'weight' => 8,
        ],
        'finance.cash_income_yoy' => [
          'id' => 'finance.cash_income_yoy',
          'section' => 'finance',
          'title' => 'Поступление ДС год к году (месяцы / недели)',
          'archetype' => 'YoYSeasonChart',
          'company_codes' => ['td', 'ah', 'sm', 'st', 'jp', 'lb', 'ev'],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 10,
        ],
        'finance.cash_income_plan_fact' => [
          'id' => 'finance.cash_income_plan_fact',
          'section' => 'finance',
          'title' => 'План-факт поступления денежных средств',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['td', 'ah', 'sm', 'st', 'jp', 'lb', 'ev'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 20,
        ],
        'finance.bdds_month' => [
          'id' => 'finance.bdds_month',
          'section' => 'finance',
          'title' => 'План-факт. Бюджет движения ДС (за месяц)',
          'archetype' => 'FinancialMatrixTable',
          'company_codes' => ['td', 'ah', 'sm', 'st', 'lb', 'ev'],
          'editable' => TRUE,
          'sensitive' => TRUE,
          'weight' => 30,
        ],
        'finance.bdds_cumulative' => [
          'id' => 'finance.bdds_cumulative',
          'section' => 'finance',
          'title' => 'План-факт. Бюджет движения ДС (нарастающий)',
          'archetype' => 'FinancialMatrixTable',
          'company_codes' => ['td', 'ah', 'sm', 'st', 'lb', 'ev'],
          'editable' => TRUE,
          'sensitive' => TRUE,
          'weight' => 40,
        ],
        'finance.bdr_month' => [
          'id' => 'finance.bdr_month',
          'section' => 'finance',
          'title' => 'План-факт. Бюджет доходов и расходов (за месяц)',
          'archetype' => 'FinancialMatrixTable',
          'company_codes' => ['td', 'ah', 'sm', 'st', 'lb', 'ev'],
          'editable' => TRUE,
          'sensitive' => TRUE,
          'weight' => 50,
        ],
        'finance.bdr_cumulative' => [
          'id' => 'finance.bdr_cumulative',
          'section' => 'finance',
          'title' => 'План-факт. Бюджет доходов и расходов (нарастающий)',
          'archetype' => 'FinancialMatrixTable',
          'company_codes' => ['td', 'ah', 'sm', 'st', 'lb', 'ev'],
          'editable' => TRUE,
          'sensitive' => TRUE,
          'weight' => 60,
        ],
        'finance.reg_expenses' => [
          'id' => 'finance.reg_expenses',
          'section' => 'finance',
          'title' => 'План-факт расходов на регистрацию СЗР',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['td'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 70,
        ],

        // --- Банковские выписки ---------------------------------------------
        'bank.daily_balances' => [
          'id' => 'bank.daily_balances',
          'section' => 'bank',
          'title' => 'Реестр банковских выписок и остатков ДС',
          'archetype' => 'TreeRegistryTable',
          'company_codes' => ['gk'],
          'editable' => FALSE,
          'sensitive' => TRUE,
          'weight' => 10,
        ],

        // --- Производство ---------------------------------------------------
        'production.daily_output' => [
          'id' => 'production.daily_output',
          'section' => 'production',
          'title' => 'Оперативный посуточный выпуск цехов (пестициды и смолы)',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['ah', 'sm'],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 10,
        ],
        'production.plan_fact' => [
          'id' => 'production.plan_fact',
          'section' => 'production',
          'title' => 'План-факт производства продукции',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['td', 'ah', 'sm', 'st', 'lb', 'ev'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 20,
        ],
        'production.by_directions' => [
          'id' => 'production.by_directions',
          'section' => 'production',
          'title' => 'Динамика производства по направлениям',
          'archetype' => 'StructureChart',
          'company_codes' => ['gk', 'ah', 'sm'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 30,
        ],
        'production.by_clients' => [
          'id' => 'production.by_clients',
          'section' => 'production',
          'title' => 'План-факт производства и услуг по заказчикам',
          'archetype' => 'StructureChart',
          'company_codes' => ['gk', 'ah'],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 40,
        ],

        // --- Склад и запасы -------------------------------------------------
        'inventory.remains_brief' => [
          'id' => 'inventory.remains_brief',
          'section' => 'inventory',
          'title' => 'Динамика остатков готовой продукции и сырья',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['td', 'ah', 'st', 'lb', 'ev'],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 10,
        ],
        'inventory.critical_remains' => [
          'id' => 'inventory.critical_remains',
          'section' => 'inventory',
          'title' => 'Складские остатки, требующие внимания (сроки годности)',
          'archetype' => 'TreeRegistryTable',
          'company_codes' => ['td'],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 20,
        ],

        // --- Закупки и ВЭД --------------------------------------------------
        'procurement.china_prices' => [
          'id' => 'procurement.china_prices',
          'section' => 'procurement',
          'title' => 'Мониторинг цен производителей в Китае и расчёт логистики',
          'archetype' => 'TreeRegistryTable',
          'company_codes' => ['td'],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 10,
        ],

        // --- Регистрации СЗР ------------------------------------------------
        'registrations.registry' => [
          'id' => 'registrations.registry',
          'section' => 'registrations',
          'title' => 'Реестр свидетельств государственной регистрации СЗР',
          'archetype' => 'TreeRegistryTable',
          'company_codes' => ['td'],
          'editable' => FALSE,
          'sensitive' => FALSE,
          'weight' => 10,
        ],

        // --- Персонал и процессы --------------------------------------------
        'hr.headcount_holding' => [
          'id' => 'hr.headcount_holding',
          'section' => 'hr',
          'title' => 'Численность по всем предприятиям Холдинга',
          'archetype' => 'StructureChart',
          'company_codes' => ['gk'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 10,
        ],
        'hr.headcount_dynamics' => [
          'id' => 'hr.headcount_dynamics',
          'section' => 'hr',
          'title' => 'Динамика среднесписочной численности персонала',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['gk', 'ah'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 20,
        ],
        'hr.interviews' => [
          'id' => 'hr.interviews',
          'section' => 'hr',
          'title' => 'Проведено собеседований (воронка подбора)',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['gk'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 30,
        ],
        'hr.documents_processed' => [
          'id' => 'hr.documents_processed',
          'section' => 'hr',
          'title' => 'Обработано документов (документооборот)',
          'archetype' => 'PlanFactChart',
          'company_codes' => ['gk'],
          'editable' => TRUE,
          'sensitive' => FALSE,
          'weight' => 40,
        ],
      ];

      $this->moduleHandler->alter('puls_widgets', $widgets);
      uasort($widgets, static fn(array $a, array $b): int => ($a['weight'] ?? 0) <=> ($b['weight'] ?? 0));
      $this->widgetsCache = $widgets;
    }

    return $this->widgetsCache;
  }

  /**
   * Возвращает описание виджета по ID.
   */
  public function get(string $widget_id): ?array {
    $all = $this->getAll();
    return $all[$widget_id] ?? NULL;
  }

  /**
   * Возвращает все виджеты указанной секции.
   *
   * @return array<string, array<string, mixed>>
   */
  public function getBySection(string $section_id): array {
    return array_filter(
      $this->getAll(),
      static fn(array $widget): bool => $widget['section'] === $section_id
    );
  }

  /**
   * Возвращает готовые клиентские пресеты виджетов для быстрого заполнения матрицы прав.
   *
   * @return array<string, array<string, mixed>>
   */
  public function getAccessPresets(): array {
    $all_ids = array_keys($this->getAll());

    $by_sections = function (array $sections, bool $include_sensitive = TRUE): array {
      $ids = [];
      foreach ($this->getAll() as $id => $widget) {
        if (!in_array($widget['section'], $sections, TRUE)) {
          continue;
        }
        if (!$include_sensitive && !empty($widget['sensitive'])) {
          continue;
        }
        $ids[] = $id;
      }
      return $ids;
    };

    return [
      'gk_exec' => [
        'label' => 'Руководитель ГК (все виджеты)',
        'widgets' => $all_ids,
      ],
      'director' => [
        'label' => 'Директор предприятия',
        'widgets' => $by_sections(['overview', 'investments', 'sales', 'debt', 'finance', 'production', 'inventory', 'hr']),
      ],
      'commerce' => [
        'label' => 'Коммерция и продажи (без наценки и БДР)',
        'widgets' => $by_sections(['overview', 'sales', 'debt', 'inventory'], FALSE),
      ],
      'finance' => [
        'label' => 'Финансы и казначейство',
        'widgets' => $by_sections(['overview', 'debt', 'finance', 'bank']),
      ],
      'production' => [
        'label' => 'Производство и склад',
        'widgets' => $by_sections(['overview', 'production', 'inventory']),
      ],
    ];
  }

  /**
   * Возвращает коды компаний, для которых в реестре определён хотя бы один виджет вне Сводки.
   *
   * @return array<int, string>
   */
  public function getCompanyCodesWithWidgets(): array {
    $codes = [];
    foreach ($this->getAll() as $widget) {
      if (($widget['section'] ?? '') === 'overview' || empty($widget['company_codes']) || !is_array($widget['company_codes'])) {
        continue;
      }
      foreach ($widget['company_codes'] as $code) {
        if (is_string($code) && $code !== '') {
          $codes[$code] = $code;
        }
      }
    }
    return array_values($codes);
  }

}
