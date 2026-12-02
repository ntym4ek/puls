<?php

declare(strict_types=1);

namespace Drupal\puls_import\Service;

//<editor-fold defaultstate="collapsed" desc="Описание: декларативный реестр 26 потоков импорта 1С JSON">
// Назначение: централизованная карта всех входящих файлов scrum_*.json из 1С:ERP и 1С:Бухгалтерии.
// Потоки разделены на две строгие очереди выполнения:
// - first_queue: справочники (контрагенты, регионы, склады, культуры, направления, номенклатура, статьи);
// - last_queue: факты, бюджеты, банковские выписки, складские остатки, цены КНР и регистрации СЗР.
// Для каждого потока задан регламентный порог свежести sla_hours (для SLA-мониторинга).
//</editor-fold>

/**
 * Реестр масок и обработчиков потоков 1С JSON-импорта.
 */
final class ImportStreamRegistry {

  /**
   * Возвращает все зарегистрированные потоки импорта в порядке очередей.
   *
   * @return array<int, array<string, mixed>>
   */
  public function getStreams(): array {
    return [
      // --- Первая очередь: справочники (обязательно до фактов) ------------
      [
        'id' => 'hb_clients',
        'title' => 'Справочник контрагентов (общий)',
        'queue' => 'first_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_hb_clients.*\.json$/iu',
        'archive' => 'dash/common',
        'service' => 'puls_import.dictionary_handler',
        'method' => 'importClients',
        'writes' => [
          ['table' => 'puls_client'],
        ],
      ],
      [
        'id' => 'hb_directions',
        'title' => 'Справочник направлений деятельности',
        'queue' => 'first_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_hb_directions.*\.json$/iu',
        'archive' => 'dash/common',
        'service' => 'puls_import.dictionary_handler',
        'method' => 'importDirections',
        'writes' => [
          ['table' => 'puls_direction'],
        ],
      ],
      [
        'id' => 'hb_nomenclature',
        'title' => 'Справочник номенклатуры (общий)',
        'queue' => 'first_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_hb_nomenclature.*\.json$/iu',
        'archive' => 'dash/common',
        'service' => 'puls_import.dictionary_handler',
        'method' => 'importNomenclature',
        'writes' => [
          ['table' => 'puls_nomenclature'],
        ],
      ],
      [
        'id' => 'hb_outcome_categories',
        'title' => 'Справочник статей расходов ДС',
        'queue' => 'first_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_hb_outcome_categories_.*\.json$/iu',
        'archive' => 'dash/rp',
        'service' => 'puls_import.dictionary_handler',
        'method' => 'importOutcomeCategories',
        'writes' => [
          ['table' => 'puls_outcome_category'],
        ],
      ],
      [
        'id' => 'td_storage',
        'title' => 'Справочник складов ТД',
        'queue' => 'first_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_td_storage_.*\.json$/iu',
        'archive' => 'dash/dep2d',
        'service' => 'puls_import.dictionary_handler',
        'method' => 'importWarehouses',
        'company_codes' => ['td'],
        'writes' => [
          ['table' => 'puls_warehouse'],
        ],
      ],
      [
        'id' => 'td_cultures',
        'title' => 'Справочник культур (СЗР)',
        'queue' => 'first_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_td_cultures_.*\.json$/iu',
        'archive' => 'dash/dep7',
        'service' => 'puls_import.dictionary_handler',
        'method' => 'importCultures',
        'company_codes' => ['td'],
        'writes' => [
          ['table' => 'puls_culture'],
        ],
      ],
      [
        'id' => 'td_region',
        'title' => 'Справочник регионов ТД',
        'queue' => 'first_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_td_region.*\.json$/iu',
        'archive' => 'dash/td',
        'service' => 'puls_import.dictionary_handler',
        'method' => 'importRegions',
        'company_codes' => ['td'],
        'writes' => [
          ['table' => 'puls_region'],
        ],
      ],
      [
        'id' => 'td_clients',
        'title' => 'Справочник клиентов ТД',
        'queue' => 'first_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_td_clients_.*\.json$/iu',
        'archive' => 'dash/td',
        'service' => 'puls_import.dictionary_handler',
        'method' => 'importClientsTd',
        'company_codes' => ['td'],
        'writes' => [
          ['table' => 'puls_client', 'source_system' => 'erp'],
        ],
      ],
      [
        'id' => 'td_nom',
        'title' => 'Справочник номенклатуры ТД',
        'queue' => 'first_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_td_nom_.*\.json$/iu',
        'archive' => 'dash/td',
        'service' => 'puls_import.dictionary_handler',
        'method' => 'importNomenclatureTd',
        'company_codes' => ['td'],
        'writes' => [
          ['table' => 'puls_nomenclature', 'source_system' => 'erp'],
        ],
      ],
      [
        'id' => 'ah_nom',
        'title' => 'Справочник номенклатуры АХ',
        'queue' => 'first_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_nom.*\.json$/iu',
        'archive' => 'dash/ah',
        'service' => 'puls_import.dictionary_handler',
        'method' => 'importNomenclatureAh',
        'company_codes' => ['ah'],
        'writes' => [
          ['table' => 'puls_nomenclature', 'source_system' => 'erp'],
        ],
      ],

      // --- Вторая очередь: факты, бюджеты и операционные реестры ----------
      [
        'id' => 'revenue',
        'title' => 'Выручка бухгалтерская',
        'queue' => 'last_queue',
        'sla_hours' => 48,
        'mask' => '/^scrum_revenue.*\.json$/iu',
        'archive' => 'dash/common',
        'service' => 'puls_import.fact_handler',
        'method' => 'importRevenue',
        'writes' => [
          ['table' => 'puls_kpi_metric', 'metric_code' => 'revenue.buh', 'source_system' => 'buh'],
        ],
      ],
      [
        'id' => 'cash_income',
        'title' => 'План/факт прихода ДС',
        'queue' => 'last_queue',
        'sla_hours' => 48,
        'mask' => '/^scrum_cash_income_.*\.json$/iu',
        'archive' => 'dash/rp',
        'service' => 'puls_import.fact_handler',
        'method' => 'importCashIncome',
        'writes' => [
          ['table' => 'puls_cash_flow', 'flow_dir' => 'in', 'source_system' => 'erp'],
        ],
      ],
      [
        'id' => 'cash_outcome',
        'title' => 'План/факт расхода ДС',
        'queue' => 'last_queue',
        'sla_hours' => 48,
        'mask' => '/^scrum_cash_outcome_.*\.json$/iu',
        'archive' => 'dash/rp',
        'service' => 'puls_import.fact_handler',
        'method' => 'importCashOutcome',
        'writes' => [
          ['table' => 'puls_cash_flow', 'flow_dir' => 'out', 'source_system' => 'buh'],
        ],
      ],
      [
        'id' => 'debt',
        'title' => 'Кредиты, займы и задолженность (сводная)',
        'queue' => 'last_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_debt_\d+_\w\w\w_.*\.json$/iu',
        'archive' => 'dash/rp',
        'service' => 'puls_import.fact_handler',
        'method' => 'importDebt',
        'writes' => [
          ['table' => 'puls_kpi_metric', 'metric_code' => ['debt.debitor', 'debt.creditor', 'debt.credit', 'debt.loan']],
        ],
      ],
      [
        'id' => 'debt_realization',
        'title' => 'Дебиторская задолженность по УПД (ERP)',
        'queue' => 'last_queue',
        'sla_hours' => 24,
        'mask' => '/^scrum_debt_realization_.*\.json$/iu',
        'archive' => 'dash/rp',
        'service' => 'puls_import.registry_handler',
        'method' => 'importDebtRealization',
        'writes' => [
          ['table' => 'puls_debt_realization'],
        ],
      ],
      [
        'id' => 'remains_brief',
        'title' => 'Остатки готовой продукции и сырья (краткие)',
        'queue' => 'last_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_remains_brief_\d.*\.json$/iu',
        'archive' => 'dash/rp',
        'service' => 'puls_import.fact_handler',
        'method' => 'importRemainsBrief',
        'writes' => [
          ['table' => 'puls_kpi_metric', 'metric_code' => 'inventory.remains_brief', 'source_system' => 'erp'],
        ],
      ],
      [
        'id' => 'production_clients',
        'title' => 'Производство по клиентам',
        'queue' => 'last_queue',
        'sla_hours' => 48,
        'mask' => '/^scrum_production_clients_\w_\d.*\.json$/iu',
        'archive' => 'dash/rp',
        'service' => 'puls_import.fact_handler',
        'method' => 'importProductionClients',
        'writes' => [
          ['table' => 'puls_trade_production', 'domain' => 'prod_client', 'source_system' => 'erp'],
        ],
      ],
      [
        'id' => 'production_volume',
        'title' => 'Объёмы производства по компаниям',
        'queue' => 'last_queue',
        'sla_hours' => 48,
        'mask' => '/^scrum_production_volume_\w_\d.*\.json$/iu',
        'archive' => 'dash/rp',
        'service' => 'puls_import.fact_handler',
        'method' => 'importProductionVolume',
        'writes' => [
          ['table' => 'puls_trade_production', 'domain' => 'prod', 'source_system' => 'erp'],
        ],
      ],
      [
        'id' => 'production_directions',
        'title' => 'Производство по направлениям (в шт.)',
        'queue' => 'last_queue',
        'sla_hours' => 48,
        'mask' => '/^scrum_production_directions_.*\.json$/iu',
        'archive' => 'dash/rp',
        'service' => 'puls_import.fact_handler',
        'method' => 'importProductionDirections',
        'writes' => [
          ['table' => 'puls_kpi_metric', 'metric_code' => 'production.by_directions', 'source_system' => 'erp'],
        ],
      ],
      [
        'id' => 'ship',
        'title' => 'Отгрузки и контракты (ERP / Бух)',
        'queue' => 'last_queue',
        'sla_hours' => 48,
        'mask' => '/^scrum_ship_\w_.*\.json$/iu',
        'archive' => 'dash/rp',
        'service' => 'puls_import.fact_handler',
        'method' => 'importShip',
        'writes' => [
          ['table' => 'puls_trade_production', 'domain' => 'ship', 'source_system' => ['erp', 'buh']],
        ],
      ],
      [
        'id' => 'ah_plan',
        'title' => 'Посуточный выпуск/план производства АХ',
        'queue' => 'last_queue',
        'sla_hours' => 24,
        'mask' => '/^scrum_plan_.*\.json$/iu',
        'archive' => 'dash/ah',
        'service' => 'puls_import.fact_handler',
        'method' => 'importProductionPlanAh',
        'company_codes' => ['ah'],
        'writes' => [
          ['table' => 'puls_trade_production', 'domain' => 'prod_plan', 'source_system' => 'erp'],
        ],
      ],
      [
        'id' => 'td_shipplan',
        'title' => 'План/факт отгрузки ТД',
        'queue' => 'last_queue',
        'sla_hours' => 48,
        'mask' => '/^scrum_td_shipplan_.*\.json$/iu',
        'archive' => 'dash/td',
        'service' => 'puls_import.fact_handler',
        'method' => 'importShipPlanTd',
        'company_codes' => ['td'],
        'writes' => [
          ['table' => 'puls_trade_production', 'domain' => 'ship', 'source_system' => 'erp'],
        ],
      ],
      [
        'id' => 'fn_bank_doc',
        'title' => 'Банковские выписки, касса и депозиты',
        'queue' => 'last_queue',
        'sla_hours' => 24,
        'mask' => '/^scrum_fn_bank_doc_.*\.json$/iu',
        'archive' => 'dash/finance',
        'service' => 'puls_import.registry_handler',
        'method' => 'importBankDocs',
        'writes' => [
          ['table' => 'puls_bank_doc'],
        ],
      ],
      [
        'id' => 'td_remains',
        'title' => 'Партионные складские остатки ТД (сроки годности)',
        'queue' => 'last_queue',
        'sla_hours' => 24,
        'mask' => '/^scrum_td_remains_\d.*\.json$/iu',
        'archive' => 'dash/dep2d',
        'service' => 'puls_import.registry_handler',
        'method' => 'importRemains',
        'company_codes' => ['td'],
        'writes' => [
          ['table' => 'puls_remains'],
        ],
      ],
      [
        'id' => 'td_manufacturers',
        'title' => 'Цены производителей КНР и курсы валют',
        'queue' => 'last_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_td_manufacturers_.*\.json$/iu',
        'archive' => 'dash/dep4',
        'service' => 'puls_import.registry_handler',
        'method' => 'importAnalogPrices',
        'company_codes' => ['td'],
        'writes' => [
          ['table' => 'puls_analog_price'],
          ['table' => 'puls_currency_rate'],
        ],
      ],
      [
        'id' => 'td_registrations',
        'title' => 'Реестр регистраций препаратов СЗР',
        'queue' => 'last_queue',
        'sla_hours' => 168,
        'mask' => '/^scrum_td_registrations_.*\.json$/iu',
        'archive' => 'dash/dep7',
        'service' => 'puls_import.registry_handler',
        'method' => 'importRegistrations',
        'company_codes' => ['td'],
        'writes' => [
          ['table' => 'puls_registration'],
          ['table' => 'puls_registration_nom'],
          ['table' => 'puls_registration_culture'],
        ],
      ],
    ];
  }

  /**
   * Определяет поток импорта по имени JSON-файла.
   *
   * @return array<string, mixed>|null
   */
  public function matchFilename(string $filename): ?array {
    $basename = basename($filename);
    foreach ($this->getStreams() as $stream) {
      if (preg_match($stream['mask'], $basename) === 1) {
        return $stream;
      }
    }
    return NULL;
  }

}
