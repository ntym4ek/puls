<?php

declare(strict_types=1);

namespace Drupal\puls_import\Service\V2;

//<editor-fold defaultstate="collapsed" desc="Описание: реестр 16 канонических потоков HTTP Push API v2">
// Назначение: единая спецификация контракта обмена v2 между 1С (ERP, Бухгалтерия, ЗУП) и порталом Puls.
// Консолидирует 26 разрозненных масок scrum_*.json в 16 строго типизированных потоков
// (7 справочников, 4 фактовых витрины включая универсальный Zero-Code поток kpi_metrics, и 5 реестров),
// а также генерирует JSON Schema (Draft 2020-12) для автоматической валидации и документирования.
//</editor-fold>

/**
 * Реестр канонических потоков HTTP Push API v2.
 */
final class CanonicalStreamRegistry {

  /**
   * Возвращает описание всех 16 канонических потоков v2.
   *
   * @return array<string, array<string, mixed>>
   */
  public function getStreams(): array {
    return [
      // --- 1. Справочники (7 потоков) --------------------------------------
      'clients' => [
        'id' => 'clients',
        'title' => 'Контрагенты (общий и ТД)',
        'category' => 'dictionary',
        'sla_hours' => 168,
        'requires_company' => TRUE,
        'allowed_modes' => ['full_replace', 'delta'],
        'writes' => [['table' => 'puls_client']],
        'legacy_streams' => ['hb_clients', 'td_clients'],
        'row_schema' => [
          'id' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'name' => ['type' => 'string', 'required' => TRUE, 'max' => 255],
          'inn' => ['type' => 'string', 'required' => FALSE, 'max' => 32],
          'client_group' => ['type' => 'string', 'required' => FALSE, 'max' => 128],
          'region_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
        ],
      ],
      'nomenclature' => [
        'id' => 'nomenclature',
        'title' => 'Номенклатура (общая, ТД и АХ)',
        'category' => 'dictionary',
        'sla_hours' => 168,
        'requires_company' => TRUE,
        'allowed_modes' => ['full_replace', 'delta'],
        'writes' => [['table' => 'puls_nomenclature']],
        'legacy_streams' => ['hb_nomenclature', 'td_nom', 'ah_nom'],
        'row_schema' => [
          'id' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'artikul' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'name' => ['type' => 'string', 'required' => TRUE, 'max' => 255],
          'unit' => ['type' => 'string', 'required' => FALSE, 'max' => 32],
          'nds' => ['type' => 'string', 'required' => FALSE, 'max' => 32],
          'nom_type' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'client_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
        ],
      ],
      'directions' => [
        'id' => 'directions',
        'title' => 'Направления деятельности',
        'category' => 'dictionary',
        'sla_hours' => 168,
        'requires_company' => FALSE,
        'allowed_modes' => ['full_replace', 'delta'],
        'writes' => [['table' => 'puls_direction']],
        'legacy_streams' => ['hb_directions'],
        'row_schema' => [
          'id' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'name' => ['type' => 'string', 'required' => TRUE, 'max' => 255],
          'sort_order' => ['type' => 'number', 'required' => FALSE],
        ],
      ],
      'regions' => [
        'id' => 'regions',
        'title' => 'Регионы (иерархический справочник)',
        'category' => 'dictionary',
        'sla_hours' => 168,
        'requires_company' => FALSE,
        'allowed_modes' => ['full_replace', 'delta'],
        'writes' => [['table' => 'puls_region']],
        'legacy_streams' => ['td_region'],
        'row_schema' => [
          'id' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'name' => ['type' => 'string', 'required' => TRUE, 'max' => 255],
          'parent_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
        ],
      ],
      'warehouses' => [
        'id' => 'warehouses',
        'title' => 'Склады',
        'category' => 'dictionary',
        'sla_hours' => 168,
        'requires_company' => FALSE,
        'allowed_modes' => ['full_replace', 'delta'],
        'writes' => [['table' => 'puls_warehouse']],
        'legacy_streams' => ['td_storage'],
        'row_schema' => [
          'id' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'name' => ['type' => 'string', 'required' => TRUE, 'max' => 255],
        ],
      ],
      'cultures' => [
        'id' => 'cultures',
        'title' => 'Сельскохозяйственные культуры (СЗР)',
        'category' => 'dictionary',
        'sla_hours' => 168,
        'requires_company' => FALSE,
        'allowed_modes' => ['full_replace', 'delta'],
        'writes' => [['table' => 'puls_culture']],
        'legacy_streams' => ['td_cultures'],
        'row_schema' => [
          'id' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'name' => ['type' => 'string', 'required' => TRUE, 'max' => 255],
        ],
      ],
      'outcome_categories' => [
        'id' => 'outcome_categories',
        'title' => 'Статьи расходов ДС',
        'category' => 'dictionary',
        'sla_hours' => 168,
        'requires_company' => FALSE,
        'allowed_modes' => ['full_replace', 'delta'],
        'writes' => [['table' => 'puls_outcome_category']],
        'legacy_streams' => ['hb_outcome_categories'],
        'row_schema' => [
          'id' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'name' => ['type' => 'string', 'required' => TRUE, 'max' => 255],
        ],
      ],

      // --- 2. Факты, планы и универсальный KPI-шлюз (4 потока) -----------
      'shipments' => [
        'id' => 'shipments',
        'title' => 'Отгрузки, планы продаж и неоплаченные контракты',
        'category' => 'fact',
        'sla_hours' => 48,
        'requires_company' => TRUE,
        'allowed_modes' => ['period_replace', 'full_replace'],
        'writes' => [['table' => 'puls_trade_production', 'domain' => 'ship']],
        'legacy_streams' => ['ship', 'td_shipplan'],
        'row_schema' => [
          'date' => ['type' => 'date', 'required' => TRUE],
          'client_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'nom_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'artikul' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'direction_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'quantity' => ['type' => 'number', 'required' => FALSE],
          'amount' => ['type' => 'number', 'required' => TRUE],
          'net_cost' => ['type' => 'number', 'required' => FALSE],
          'is_toller' => ['type' => 'bool', 'required' => FALSE],
        ],
      ],
      'cash_flow' => [
        'id' => 'cash_flow',
        'title' => 'Движение денежных средств (приход и расход, план/факт)',
        'category' => 'fact',
        'sla_hours' => 48,
        'requires_company' => TRUE,
        'allowed_modes' => ['period_replace'],
        'writes' => [['table' => 'puls_cash_flow']],
        'legacy_streams' => ['cash_income', 'cash_outcome'],
        'row_schema' => [
          'date' => ['type' => 'date', 'required' => TRUE],
          'client_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'direction_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'category_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'amount' => ['type' => 'number', 'required' => TRUE],
        ],
      ],
      'production' => [
        'id' => 'production',
        'title' => 'Производство (объёмы, клиенты, направления и выпуск АХ)',
        'category' => 'fact',
        'sla_hours' => 48,
        'requires_company' => TRUE,
        'allowed_modes' => ['period_replace'],
        'writes' => [
          ['table' => 'puls_trade_production'],
          ['table' => 'puls_kpi_metric', 'metric_code' => 'production.by_directions'],
        ],
        'legacy_streams' => ['production_volume', 'production_clients', 'production_directions', 'ah_plan'],
        'row_schema' => [
          'date' => ['type' => 'date', 'required' => TRUE],
          'client_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'nom_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'artikul' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'direction_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'direction_name' => ['type' => 'string', 'required' => FALSE, 'max' => 255],
          'quantity' => ['type' => 'number', 'required' => TRUE],
        ],
      ],
      'kpi_metrics' => [
        'id' => 'kpi_metrics',
        'title' => 'Универсальный шлюз KPI, выручки, долгов, БДР/БДДС и HR',
        'category' => 'fact',
        'sla_hours' => 48,
        'requires_company' => TRUE,
        'allowed_modes' => ['period_replace'],
        'writes' => [['table' => 'puls_kpi_metric']],
        'legacy_streams' => ['revenue', 'debt', 'remains_brief'],
        'allowed_metric_prefixes' => [
          'revenue.',
          'debt.',
          'inventory.',
          'production.',
          'hr.',
          'investments.',
          'bdr.',
          'bdds.',
          'manual.',
        ],
        'row_schema' => [
          'metric_code' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'date' => ['type' => 'date', 'required' => TRUE],
          'dimension_type' => ['type' => 'string', 'required' => FALSE, 'max' => 32],
          'dimension_id' => ['type' => 'number', 'required' => FALSE],
          'sub_key' => ['type' => 'string', 'required' => FALSE, 'max' => 191],
          'value_money' => ['type' => 'number', 'required' => FALSE],
          'value_money_extra' => ['type' => 'number', 'required' => FALSE],
          'value_units' => ['type' => 'number', 'required' => FALSE],
          'payload' => ['type' => 'string', 'required' => FALSE],
        ],
      ],

      // --- 3. Операционные реестры (5 потоков) -----------------------------
      'bank_docs' => [
        'id' => 'bank_docs',
        'title' => 'Банковские выписки, касса и депозиты',
        'category' => 'registry',
        'sla_hours' => 24,
        'requires_company' => FALSE,
        'allowed_modes' => ['period_replace', 'full_replace'],
        'writes' => [['table' => 'puls_bank_doc']],
        'legacy_streams' => ['fn_bank_doc'],
        'row_schema' => [
          'datetime' => ['type' => 'datetime', 'required' => TRUE],
          'doc_type' => ['type' => 'enum', 'values' => ['1', '2', '3'], 'required' => TRUE],
          'is_balance' => ['type' => 'bool', 'required' => FALSE],
          'income' => ['type' => 'number', 'required' => FALSE],
          'outcome' => ['type' => 'number', 'required' => FALSE],
          'agent' => ['type' => 'string', 'required' => FALSE, 'max' => 255],
          'purpose' => ['type' => 'string', 'required' => FALSE],
        ],
      ],
      'debt_realization' => [
        'id' => 'debt_realization',
        'title' => 'Дебиторская задолженность по УПД (ERP)',
        'category' => 'registry',
        'sla_hours' => 24,
        'requires_company' => TRUE,
        'allowed_modes' => ['full_replace'],
        'writes' => [['table' => 'puls_debt_realization']],
        'legacy_streams' => ['debt_realization'],
        'row_schema' => [
          'client_id' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'client_name' => ['type' => 'string', 'required' => FALSE, 'max' => 255],
          'client_inn' => ['type' => 'string', 'required' => FALSE, 'max' => 32],
          'contract_num' => ['type' => 'string', 'required' => FALSE, 'max' => 128],
          'contract_date' => ['type' => 'date', 'required' => FALSE],
          'order_num' => ['type' => 'string', 'required' => FALSE, 'max' => 128],
          'order_date' => ['type' => 'date', 'required' => FALSE],
          'doc_id' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'doc_num' => ['type' => 'string', 'required' => FALSE, 'max' => 128],
          'doc_date' => ['type' => 'date', 'required' => FALSE],
          'due_date' => ['type' => 'date', 'required' => FALSE],
          'doc_amount' => ['type' => 'number', 'required' => FALSE],
          'debt_amount' => ['type' => 'number', 'required' => TRUE],
          'in_legal' => ['type' => 'bool', 'required' => FALSE],
        ],
      ],
      'remains' => [
        'id' => 'remains',
        'title' => 'Партионные складские остатки ТД (сроки годности)',
        'category' => 'registry',
        'sla_hours' => 24,
        'requires_company' => TRUE,
        'allowed_modes' => ['full_replace', 'period_replace'],
        'writes' => [['table' => 'puls_remains']],
        'legacy_streams' => ['td_remains'],
        'row_schema' => [
          'date' => ['type' => 'date', 'required' => TRUE],
          'warehouse_id' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'nom_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'artikul' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'exp_date' => ['type' => 'date', 'required' => FALSE],
          'quantity' => ['type' => 'number', 'required' => TRUE],
          'price' => ['type' => 'number', 'required' => FALSE],
        ],
      ],
      'analog_prices' => [
        'id' => 'analog_prices',
        'title' => 'Цены производителей КНР и курсы валют',
        'category' => 'registry',
        'sla_hours' => 168,
        'requires_company' => TRUE,
        'allowed_modes' => ['period_replace', 'delta'],
        'writes' => [
          ['table' => 'puls_analog_price'],
          ['table' => 'puls_currency_rate'],
        ],
        'legacy_streams' => ['td_manufacturers'],
        'row_schema' => [
          'doc_id' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'date' => ['type' => 'date', 'required' => TRUE],
          'nom_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'artikul' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'manufacturer' => ['type' => 'string', 'required' => FALSE, 'max' => 255],
          'price' => ['type' => 'number', 'required' => TRUE],
          'delivery_china' => ['type' => 'number', 'required' => FALSE],
          'customs_tax' => ['type' => 'number', 'required' => FALSE],
          'delivery_russia' => ['type' => 'number', 'required' => FALSE],
        ],
      ],
      'registrations' => [
        'id' => 'registrations',
        'title' => 'Реестр регистраций препаратов СЗР',
        'category' => 'registry',
        'sla_hours' => 168,
        'requires_company' => TRUE,
        'allowed_modes' => ['full_replace', 'delta'],
        'writes' => [
          ['table' => 'puls_registration'],
          ['table' => 'puls_registration_nom'],
          ['table' => 'puls_registration_culture'],
        ],
        'legacy_streams' => ['td_registrations'],
        'row_schema' => [
          'id' => ['type' => 'string', 'required' => TRUE, 'max' => 64],
          'reg_type' => ['type' => 'enum', 'values' => ['base', 'ext', 'add'], 'required' => FALSE],
          'base_id' => ['type' => 'string', 'required' => FALSE, 'max' => 64],
          'cert_num' => ['type' => 'string', 'required' => FALSE, 'max' => 128],
          'reg_num' => ['type' => 'string', 'required' => FALSE, 'max' => 128],
          'date_from' => ['type' => 'date', 'required' => FALSE],
          'date_to' => ['type' => 'date', 'required' => FALSE],
          'is_active' => ['type' => 'bool', 'required' => FALSE],
          'artikuls' => ['type' => 'string_array', 'required' => TRUE],
          'culture_ids' => ['type' => 'string_array', 'required' => FALSE],
        ],
      ],
    ];
  }

  /**
   * Возвращает метаданные одного потока v2 по идентификатору.
   *
   * @return array<string, mixed>|null
   */
  public function getStream(string $streamId): ?array {
    $streams = $this->getStreams();
    return $streams[$streamId] ?? NULL;
  }

  /**
   * Строит JSON Schema (Draft 2020-12) для конверта и строк указанного потока.
   *
   * @return array<string, mixed>|null
   */
  public function buildJsonSchema(string $streamId): ?array {
    $stream = $this->getStream($streamId);
    if ($stream === NULL) {
      return NULL;
    }

    $rowProps = [];
    $rowRequired = [];
    foreach ($stream['row_schema'] as $field => $rule) {
      $prop = match ($rule['type']) {
        'number' => ['type' => ['number', 'string']],
        'bool' => ['type' => ['boolean', 'integer']],
        'date' => ['type' => 'string', 'format' => 'date', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
        'datetime' => ['type' => 'string'],
        'enum' => ['type' => ['string', 'integer'], 'enum' => $rule['values'] ?? []],
        'string_array' => ['type' => 'array', 'items' => ['type' => 'string']],
        default => ['type' => 'string'],
      };
      if (!empty($rule['max']) && ($prop['type'] ?? '') === 'string') {
        $prop['maxLength'] = (int) $rule['max'];
      }
      $rowProps[$field] = $prop;
      if (!empty($rule['required'])) {
        $rowRequired[] = $field;
      }
    }

    return [
      '$schema' => 'https://json-schema.org/draft/2020-12/schema',
      'title' => sprintf('Puls Ingest v2: %s (%s)', $stream['id'], $stream['title']),
      'type' => 'object',
      'required' => ['schema_version', 'stream', 'batch_id', 'generated_at', 'source', 'scope', 'rows'],
      'properties' => [
        'schema_version' => ['type' => 'string', 'const' => '2.0'],
        'stream' => ['type' => 'string', 'const' => $stream['id']],
        'batch_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
        'generated_at' => ['type' => ['string', 'integer']],
        'source' => [
          'type' => 'object',
          'required' => $stream['requires_company'] ? ['system', 'inn'] : ['system'],
          'properties' => [
            'system' => ['type' => 'string', 'enum' => ['erp', 'buh', 'zup', 'manual']],
            'base' => ['type' => 'string'],
            'inn' => ['type' => 'string'],
            'company_name' => ['type' => 'string'],
          ],
        ],
        'scope' => [
          'type' => 'object',
          'required' => ['mode'],
          'properties' => [
            'mode' => ['type' => 'string', 'enum' => $stream['allowed_modes']],
            'record_type' => ['type' => 'string', 'enum' => ['fact', 'plan', 'deal']],
            'date_from' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
            'date_to' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
            'month' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}$'],
            'flow_dir' => ['type' => 'string', 'enum' => ['in', 'out']],
            'granularity' => ['type' => 'string', 'enum' => ['company', 'client', 'direction', 'nomenclature']],
            'metric_code' => ['type' => 'string'],
          ],
        ],
        'controls' => [
          'type' => 'object',
          'properties' => [
            'row_count' => ['type' => 'integer', 'minimum' => 0],
            'sum_amount' => ['type' => 'number'],
            'sha256' => ['type' => 'string'],
          ],
        ],
        'deactivate_ids' => [
          'type' => 'array',
          'items' => ['type' => 'string'],
        ],
        'rows' => [
          'type' => 'array',
          'items' => [
            'type' => 'object',
            'required' => $rowRequired,
            'properties' => $rowProps,
          ],
        ],
      ],
    ];
  }

}
