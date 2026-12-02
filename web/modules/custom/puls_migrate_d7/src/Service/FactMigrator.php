<?php

declare(strict_types=1);

namespace Drupal\puls_migrate_d7\Service;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: мигратор аналитических витрин фактов Drupal 7 -> Puls">
// Назначение: переносит все аналитические данные с сохранением точности сумм и дат (строго UTC gmdate):
// 1) puls_kpi_metric <- eck_manual (8 бандлов), eck_revenue, eck_debt (NULL source -> buh), remains_brief;
// 2) puls_trade_production <- eck_ship (ship/accounts), eck_plan, eck_production (production/clients);
// 3) puls_cash_flow <- eck_cash_income (cash_income/accounts), eck_cash_outcome.
// Потоковое чтение по ключевому id и пакетная вставка гарантируют низкий расход памяти на больших дампах.
//</editor-fold>

/**
 * Сервис миграции аналитических витрин фактов из Drupal 7 в Puls.
 */
final class FactMigrator {

  private const READ_CHUNK = 2000;
  private const INSERT_CHUNK = 1000;

  /**
   * Преобразование числовых типов план/факт/контракт в строковые коды.
   *
   * @var array<string, string>
   */
  private const TYPE_MAP = [
    '1' => 'plan',
    '2' => 'fact',
    '3' => 'deal',
  ];

  /**
   * Соответствие kind таблицы eck_debt кодам metric_code.
   *
   * @var array<string, string>
   */
  private const DEBT_KIND_METRIC = [
    '1' => 'debt.debitor',
    '2' => 'debt.creditor',
    '3' => 'debt.credit',
    '4' => 'debt.loan',
  ];

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * Переносит все три аналитические витрины фактов.
   *
   * @param array<string, mixed> $maps
   *   Карты соответствия справочников от DictionaryMigrator.
   *
   * @return array<string, mixed>
   */
  public function migrate(Connection $legacy, array $maps): array {
    $started = microtime(TRUE);

    // Очищаем целевые витрины строго вне транзакций (MySQL TRUNCATE вызывает implicit commit).
    foreach (['puls_kpi_metric', 'puls_trade_production', 'puls_cash_flow'] as $table) {
      $this->database->truncate($table)->execute();
    }

    $counts = [
      'manual' => $this->migrateManual($legacy, $maps),
      'revenue' => $this->migrateRevenue($legacy, $maps),
      'debt' => $this->migrateDebt($legacy, $maps),
      'remains_brief' => $this->migrateRemainsBrief($legacy, $maps),
      'ship' => $this->migrateShip($legacy, $maps),
      'plan' => $this->migratePlan($legacy, $maps),
      'production' => $this->migrateProduction($legacy, $maps),
      'cash_income' => $this->migrateCashIncome($legacy, $maps),
      'cash_outcome' => $this->migrateCashOutcome($legacy, $maps),
    ];

    return [
      'counts' => $counts,
      'elapsed_sec' => round(microtime(TRUE) - $started, 2),
    ];
  }

  /**
   * Миграция eck_manual (все 8 бандлов) -> puls_kpi_metric.
   *
   * @param array<string, mixed> $maps
   */
  private function migrateManual(Connection $legacy, array $maps): int {
    $total = 0;
    $lastId = 0;
    $batch = [];
    $fields = [
      'metric_code', 'company_id', 'source_system', 'record_type', 'period_date',
      'dimension_type', 'dimension_id', 'sub_key', 'value_money', 'value_money_extra',
      'value_units', 'payload', 'updated_at',
    ];

    $hasNameTable = $legacy->schema()->tableExists('field_data_field_m_name');
    $nameSelect = $hasNameTable ? 'fn.field_m_name_value AS sub_name' : "'' AS sub_name";
    $nameJoin = $hasNameTable
      ? 'LEFT JOIN {field_data_field_m_name} fn ON fn.entity_id = m.id AND fn.entity_type = :et AND fn.deleted = 0 AND fn.delta = 0'
      : '';

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT m.id, m.type, m.created,
                fc.field_m_company_tid AS comp_tid,
                fdt.field_m_date_value AS date_ts,
                ft.field_m_type_value AS rec_type,
                fa.field_m_amount_value AS amount,
                fam.field_m_amount_month_value AS amount_month,
                fv.field_m_volume_value AS volume,
                fcb.field_m_category_tid AS bdr_tid,
                fcbdds.field_m_category_bdds_tid AS bdds_tid,
                fdir.field_m_direction_tid AS dir_tid,
                ' . $nameSelect . '
         FROM {eck_manual} m
         LEFT JOIN {field_data_field_m_company} fc ON fc.entity_id = m.id AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_m_date} fdt ON fdt.entity_id = m.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_m_type} ft ON ft.entity_id = m.id AND ft.entity_type = :et AND ft.deleted = 0 AND ft.delta = 0
         LEFT JOIN {field_data_field_m_amount} fa ON fa.entity_id = m.id AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0
         LEFT JOIN {field_data_field_m_amount_month} fam ON fam.entity_id = m.id AND fam.entity_type = :et AND fam.deleted = 0 AND fam.delta = 0
         LEFT JOIN {field_data_field_m_volume} fv ON fv.entity_id = m.id AND fv.entity_type = :et AND fv.deleted = 0 AND fv.delta = 0
         LEFT JOIN {field_data_field_m_category} fcb ON fcb.entity_id = m.id AND fcb.entity_type = :et AND fcb.deleted = 0 AND fcb.delta = 0
         LEFT JOIN {field_data_field_m_category_bdds} fcbdds ON fcbdds.entity_id = m.id AND fcbdds.entity_type = :et AND fcbdds.deleted = 0 AND fcbdds.delta = 0
         LEFT JOIN {field_data_field_m_direction} fdir ON fdir.entity_id = m.id AND fdir.entity_type = :et AND fdir.deleted = 0 AND fdir.delta = 0
         ' . $nameJoin . '
         WHERE m.id > :last_id
           AND m.type <> :skip_bundle
         ORDER BY m.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'manual', ':last_id' => $lastId, ':skip_bundle' => 'production_by_directions']
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $bundle = (string) $row->type;
        $dimType = '';
        $dimId = 0;

        if ($bundle === 'bdr') {
          $dimType = 'bdr_item';
          $dimId = $maps['bdr'][(int) ($row->bdr_tid ?? 0)] ?? 0;
        }
        elseif ($bundle === 'bdds') {
          $dimType = 'bdds_item';
          $dimId = $maps['bdds'][(int) ($row->bdds_tid ?? 0)] ?? 0;
        }
        elseif (str_contains($bundle, 'by_directions')) {
          $dimType = 'direction';
          $dimId = $maps['direction'][(int) ($row->dir_tid ?? 0)] ?? 0;
        }

        $batch[] = [
          'metric_code' => $this->trunc('manual.' . $bundle, 64),
          'company_id' => $maps['company_by_tid'][(int) ($row->comp_tid ?? 0)] ?? 0,
          'source_system' => 'manual',
          'record_type' => self::TYPE_MAP[(string) ($row->rec_type ?? '')] ?? 'fact',
          'period_date' => $this->tsToDate($row->date_ts),
          'dimension_type' => $dimType,
          'dimension_id' => $dimId,
          'sub_key' => $this->trunc(trim((string) ($row->sub_name ?? '')), 191),
          'value_money' => (string) ($row->amount ?? '0.00'),
          'value_money_extra' => (string) ($row->amount_month ?? '0.00'),
          'value_units' => (string) ($row->volume ?? '0.0000'),
          'payload' => NULL,
          'updated_at' => (int) ($row->created ?? 0),
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_kpi_metric', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_kpi_metric', $fields, $batch);
      $total += count($batch);
    }

    return $total;
  }

  /**
   * Миграция eck_revenue -> puls_kpi_metric (metric_code='revenue.buh').
   *
   * @param array<string, mixed> $maps
   */
  private function migrateRevenue(Connection $legacy, array $maps): int {
    if (!$legacy->schema()->tableExists('eck_revenue')) {
      return 0;
    }

    $total = 0;
    $lastId = 0;
    $batch = [];
    $fields = [
      'metric_code', 'company_id', 'source_system', 'record_type', 'period_date',
      'dimension_type', 'dimension_id', 'sub_key', 'value_money', 'value_money_extra',
      'value_units', 'payload', 'updated_at',
    ];

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT r.id, r.created,
                fc.field_revenue_company_value AS comp_code,
                fdt.field_revenue_date_value AS date_ts,
                ft.field_revenue_type_value AS rev_type,
                fa.field_revenue_amount_value AS amount
         FROM {eck_revenue} r
         LEFT JOIN {field_data_field_revenue_company} fc ON fc.entity_id = r.id AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_revenue_date} fdt ON fdt.entity_id = r.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_revenue_type} ft ON ft.entity_id = r.id AND ft.entity_type = :et AND ft.deleted = 0 AND ft.delta = 0
         LEFT JOIN {field_data_field_revenue_amount} fa ON fa.entity_id = r.id AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0
         WHERE r.id > :last_id
         ORDER BY r.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'revenue', ':last_id' => $lastId]
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $code = strtolower(trim((string) ($row->comp_code ?? '')));

        $batch[] = [
          'metric_code' => 'revenue.buh',
          'company_id' => $maps['company_by_code'][$code] ?? 0,
          'source_system' => 'buh',
          'record_type' => 'fact',
          'period_date' => $this->tsToDate($row->date_ts),
          'dimension_type' => 'revenue_type',
          'dimension_id' => 0,
          'sub_key' => $this->trunc(trim((string) ($row->rev_type ?? '')), 191),
          'value_money' => (string) ($row->amount ?? '0.00'),
          'value_money_extra' => '0.00',
          'value_units' => '0.0000',
          'payload' => NULL,
          'updated_at' => (int) ($row->created ?? 0),
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_kpi_metric', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_kpi_metric', $fields, $batch);
      $total += count($batch);
    }

    return $total;
  }

  /**
   * Миграция eck_debt -> puls_kpi_metric (NULL source в неручных строках -> 'buh').
   *
   * @param array<string, mixed> $maps
   */
  private function migrateDebt(Connection $legacy, array $maps): int {
    $total = 0;
    $lastId = 0;
    $batch = [];
    $fields = [
      'metric_code', 'company_id', 'source_system', 'record_type', 'period_date',
      'dimension_type', 'dimension_id', 'sub_key', 'value_money', 'value_money_extra',
      'value_units', 'payload', 'updated_at',
    ];

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT d.id, d.created,
                fc.field_d_company_tid AS comp_tid,
                fdt.field_d_date_value AS date_ts,
                ft.field_d_type_value AS rec_type,
                fk.field_d_kind_value AS kind,
                fs.field_d_source_value AS src,
                fm.field_d_is_manual_value AS is_manual,
                fcat.field_d_category_value AS cat,
                fn.field_d_name_value AS dname,
                fa1.field_d_amount_value AS amount1,
                fa2.field_d_amount2_value AS amount2
         FROM {eck_debt} d
         LEFT JOIN {field_data_field_d_company} fc ON fc.entity_id = d.id AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_d_date} fdt ON fdt.entity_id = d.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_d_type} ft ON ft.entity_id = d.id AND ft.entity_type = :et AND ft.deleted = 0 AND ft.delta = 0
         LEFT JOIN {field_data_field_d_kind} fk ON fk.entity_id = d.id AND fk.entity_type = :et AND fk.deleted = 0 AND fk.delta = 0
         LEFT JOIN {field_data_field_d_source} fs ON fs.entity_id = d.id AND fs.entity_type = :et AND fs.deleted = 0 AND fs.delta = 0
         LEFT JOIN {field_data_field_d_is_manual} fm ON fm.entity_id = d.id AND fm.entity_type = :et AND fm.deleted = 0 AND fm.delta = 0
         LEFT JOIN {field_data_field_d_category} fcat ON fcat.entity_id = d.id AND fcat.entity_type = :et AND fcat.deleted = 0 AND fcat.delta = 0
         LEFT JOIN {field_data_field_d_name} fn ON fn.entity_id = d.id AND fn.entity_type = :et AND fn.deleted = 0 AND fn.delta = 0
         LEFT JOIN {field_data_field_d_amount} fa1 ON fa1.entity_id = d.id AND fa1.entity_type = :et AND fa1.deleted = 0 AND fa1.delta = 0
         LEFT JOIN {field_data_field_d_amount2} fa2 ON fa2.entity_id = d.id AND fa2.entity_type = :et AND fa2.deleted = 0 AND fa2.delta = 0
         WHERE d.id > :last_id
         ORDER BY d.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'debt', ':last_id' => $lastId]
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $isManual = (int) ($row->is_manual ?? 0) === 1;
        $rawSrc = strtolower(trim((string) ($row->src ?? '')));
        if ($isManual) {
          $sourceSystem = 'manual';
        }
        elseif (in_array($rawSrc, ['erp', 'buh'], TRUE)) {
          $sourceSystem = $rawSrc;
        }
        else {
          // Согласовано: NULL/пустой source для eck_debt считается бухгалтерией (buh).
          $sourceSystem = 'buh';
        }

        $kind = trim((string) ($row->kind ?? '1'));
        $batch[] = [
          'metric_code' => self::DEBT_KIND_METRIC[$kind] ?? 'debt.other',
          'company_id' => $maps['company_by_tid'][(int) ($row->comp_tid ?? 0)] ?? 0,
          'source_system' => $sourceSystem,
          'record_type' => self::TYPE_MAP[(string) ($row->rec_type ?? '')] ?? 'fact',
          'period_date' => $this->tsToDate($row->date_ts),
          'dimension_type' => 'debt_category',
          'dimension_id' => (int) ($row->cat ?? 0),
          'sub_key' => $this->trunc(trim((string) ($row->dname ?? '')), 191),
          'value_money' => (string) ($row->amount1 ?? '0.00'),
          'value_money_extra' => (string) ($row->amount2 ?? '0.00'),
          'value_units' => '0.0000',
          'payload' => json_encode(['legacy_id' => $lastId, 'is_manual' => $isManual ? 1 : 0], JSON_UNESCAPED_UNICODE),
          'updated_at' => (int) ($row->created ?? 0),
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_kpi_metric', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_kpi_metric', $fields, $batch);
      $total += count($batch);
    }

    return $total;
  }

  /**
   * Миграция eck_remains (type='remains_brief') -> puls_kpi_metric.
   *
   * Внимание: таблица eck_remains в D7 не содержит колонки created.
   *
   * @param array<string, mixed> $maps
   */
  private function migrateRemainsBrief(Connection $legacy, array $maps): int {
    if (!$legacy->schema()->tableExists('eck_remains')) {
      return 0;
    }

    $total = 0;
    $lastId = 0;
    $batch = [];
    $fields = [
      'metric_code', 'company_id', 'source_system', 'record_type', 'period_date',
      'dimension_type', 'dimension_id', 'sub_key', 'value_money', 'value_money_extra',
      'value_units', 'payload', 'updated_at',
    ];

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT r.id,
                fc.field_rm_company_tid AS comp_tid,
                fdt.field_rm_date_value AS date_ts,
                fcat.field_rm_category_value AS category,
                fa.field_rm_amount_value AS amount
         FROM {eck_remains} r
         LEFT JOIN {field_data_field_rm_company} fc ON fc.entity_id = r.id AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_rm_date} fdt ON fdt.entity_id = r.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_rm_category} fcat ON fcat.entity_id = r.id AND fcat.entity_type = :et AND fcat.deleted = 0 AND fcat.delta = 0
         LEFT JOIN {field_data_field_rm_amount} fa ON fa.entity_id = r.id AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0
         WHERE r.type = :bundle AND r.id > :last_id
         ORDER BY r.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'remains', ':bundle' => 'remains_brief', ':last_id' => $lastId]
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $batch[] = [
          'metric_code' => 'inventory.remains_brief',
          'company_id' => $maps['company_by_tid'][(int) ($row->comp_tid ?? 0)] ?? 0,
          'source_system' => 'erp',
          'record_type' => 'fact',
          'period_date' => $this->tsToDate($row->date_ts),
          'dimension_type' => 'remains_category',
          'dimension_id' => 0,
          'sub_key' => $this->trunc(trim((string) ($row->category ?? '')), 191),
          'value_money' => (string) ($row->amount ?? '0.00'),
          'value_money_extra' => '0.00',
          'value_units' => '0.0000',
          'payload' => NULL,
          'updated_at' => 0,
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_kpi_metric', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_kpi_metric', $fields, $batch);
      $total += count($batch);
    }

    return $total;
  }

  /**
   * Миграция eck_ship (бандлы ship=erp и accounts=buh) -> puls_trade_production.
   *
   * @param array<string, mixed> $maps
   */
  private function migrateShip(Connection $legacy, array $maps): int {
    $total = 0;
    $lastId = 0;
    $batch = [];
    $fields = [
      'domain', 'company_id', 'source_system', 'record_type', 'record_date',
      'client_id', 'nom_id', 'direction_id', 'quantity', 'amount', 'net_cost',
      'is_toller', 'is_manual',
    ];

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT s.id, s.type,
                fc.field_s_company_tid AS comp_tid,
                fdt.field_s_date_value AS date_ts,
                ft.field_s_type_value AS rec_type,
                fcl.field_s_client_tid AS client_tid,
                fn.field_s_nomenklatura_tid AS nom_tid,
                fdir.field_s_direction_tid AS dir_tid,
                fq.field_s_quantity_value AS qty,
                fa.field_s_amount_value AS amount,
                fnc.field_s_net_cost_value AS net_cost,
                ftol.field_s_is_toller_value AS is_toller,
                fm.field_s_is_manual_value AS is_manual
         FROM {eck_ship} s
         LEFT JOIN {field_data_field_s_company} fc ON fc.entity_id = s.id AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_s_date} fdt ON fdt.entity_id = s.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_s_type} ft ON ft.entity_id = s.id AND ft.entity_type = :et AND ft.deleted = 0 AND ft.delta = 0
         LEFT JOIN {field_data_field_s_client} fcl ON fcl.entity_id = s.id AND fcl.entity_type = :et AND fcl.deleted = 0 AND fcl.delta = 0
         LEFT JOIN {field_data_field_s_nomenklatura} fn ON fn.entity_id = s.id AND fn.entity_type = :et AND fn.deleted = 0 AND fn.delta = 0
         LEFT JOIN {field_data_field_s_direction} fdir ON fdir.entity_id = s.id AND fdir.entity_type = :et AND fdir.deleted = 0 AND fdir.delta = 0
         LEFT JOIN {field_data_field_s_quantity} fq ON fq.entity_id = s.id AND fq.entity_type = :et AND fq.deleted = 0 AND fq.delta = 0
         LEFT JOIN {field_data_field_s_amount} fa ON fa.entity_id = s.id AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0
         LEFT JOIN {field_data_field_s_net_cost} fnc ON fnc.entity_id = s.id AND fnc.entity_type = :et AND fnc.deleted = 0 AND fnc.delta = 0
         LEFT JOIN {field_data_field_s_is_toller} ftol ON ftol.entity_id = s.id AND ftol.entity_type = :et AND ftol.deleted = 0 AND ftol.delta = 0
         LEFT JOIN {field_data_field_s_is_manual} fm ON fm.entity_id = s.id AND fm.entity_type = :et AND fm.deleted = 0 AND fm.delta = 0
         WHERE s.id > :last_id
         ORDER BY s.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'ship', ':last_id' => $lastId]
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $src = ((string) $row->type === 'accounts') ? 'buh' : 'erp';

        $batch[] = [
          'domain' => 'ship',
          'company_id' => $maps['company_by_tid'][(int) ($row->comp_tid ?? 0)] ?? 0,
          'source_system' => $src,
          'record_type' => self::TYPE_MAP[(string) ($row->rec_type ?? '')] ?? 'fact',
          'record_date' => $this->tsToDate($row->date_ts),
          'client_id' => $maps['client'][(int) ($row->client_tid ?? 0)] ?? 0,
          'nom_id' => $maps['nomenclature'][(int) ($row->nom_tid ?? 0)] ?? 0,
          'direction_id' => $maps['direction'][(int) ($row->dir_tid ?? 0)] ?? 0,
          'quantity' => (string) ($row->qty ?? '0.0000'),
          'amount' => (string) ($row->amount ?? '0.00'),
          'net_cost' => (string) ($row->net_cost ?? '0.00'),
          'is_toller' => (int) ($row->is_toller ?? 0) ? 1 : 0,
          'is_manual' => (int) ($row->is_manual ?? 0) ? 1 : 0,
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_trade_production', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_trade_production', $fields, $batch);
      $total += count($batch);
    }

    return $total;
  }

  /**
   * Миграция eck_plan (посуточный выпуск Агрохимиката) -> puls_trade_production (domain='prod_plan').
   *
   * @param array<string, mixed> $maps
   */
  private function migratePlan(Connection $legacy, array $maps): int {
    if (!$legacy->schema()->tableExists('eck_plan')) {
      return 0;
    }

    $ahCompanyId = $maps['company_by_code']['ah'] ?? 0;
    $total = 0;
    $lastId = 0;
    $batch = [];
    $fields = [
      'domain', 'company_id', 'source_system', 'record_type', 'record_date',
      'client_id', 'nom_id', 'direction_id', 'quantity', 'amount', 'net_cost',
      'is_toller', 'is_manual',
    ];

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT p.id,
                fdt.field_date_value AS date_ts,
                ff.field_is_fact_value AS is_fact,
                fm.field_is_manual_value AS is_manual,
                fn.field_nomenklatura_tid AS nom_tid,
                fo.field_output_value AS output_val
         FROM {eck_plan} p
         LEFT JOIN {field_data_field_date} fdt ON fdt.entity_id = p.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_is_fact} ff ON ff.entity_id = p.id AND ff.entity_type = :et AND ff.deleted = 0 AND ff.delta = 0
         LEFT JOIN {field_data_field_is_manual} fm ON fm.entity_id = p.id AND fm.entity_type = :et AND fm.deleted = 0 AND fm.delta = 0
         LEFT JOIN {field_data_field_nomenklatura} fn ON fn.entity_id = p.id AND fn.entity_type = :et AND fn.deleted = 0 AND fn.delta = 0
         LEFT JOIN {field_data_field_output} fo ON fo.entity_id = p.id AND fo.entity_type = :et AND fo.deleted = 0 AND fo.delta = 0
         WHERE p.id > :last_id
         ORDER BY p.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'plan', ':last_id' => $lastId]
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $batch[] = [
          'domain' => 'prod_plan',
          'company_id' => $ahCompanyId,
          'source_system' => 'erp',
          'record_type' => (int) ($row->is_fact ?? 0) === 1 ? 'fact' : 'plan',
          'record_date' => $this->tsToDate($row->date_ts),
          'client_id' => 0,
          'nom_id' => $maps['nomenclature'][(int) ($row->nom_tid ?? 0)] ?? 0,
          'direction_id' => 0,
          'quantity' => (string) ($row->output_val ?? '0.0000'),
          'amount' => '0.00',
          'net_cost' => '0.00',
          'is_toller' => 0,
          'is_manual' => (int) ($row->is_manual ?? 0) ? 1 : 0,
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_trade_production', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_trade_production', $fields, $batch);
      $total += count($batch);
    }

    return $total;
  }

  /**
   * Миграция eck_production (production/clients -> puls_trade_production, directions -> puls_kpi_metric).
   *
   * @param array<string, mixed> $maps
   */
  private function migrateProduction(Connection $legacy, array $maps): int {
    if (!$legacy->schema()->tableExists('eck_production')) {
      return 0;
    }

    $ahCompanyId = $maps['company_by_code']['ah'] ?? 0;
    $total = 0;
    $lastId = 0;
    $batch = [];
    $kpiBatch = [];
    $fields = [
      'domain', 'company_id', 'source_system', 'record_type', 'record_date',
      'client_id', 'nom_id', 'direction_id', 'quantity', 'amount', 'net_cost',
      'is_toller', 'is_manual',
    ];
    $kpiFields = [
      'metric_code', 'company_id', 'source_system', 'record_type', 'period_date',
      'dimension_type', 'dimension_id', 'sub_key', 'value_money', 'value_money_extra',
      'value_units', 'payload', 'updated_at',
    ];

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT pr.id, pr.type, pr.created,
                fc.field_prod_company_tid AS comp_tid,
                fcl.field_prod_client_tid AS client_tid,
                fdir.field_prod_direction_tid AS dir_tid,
                fdt.field_prod_date_value AS date_ts,
                ft.field_prod_type_value AS rec_type,
                fv.field_prod_volume_value AS volume,
                fm.field_prod_is_manual_value AS is_manual
         FROM {eck_production} pr
         LEFT JOIN {field_data_field_prod_company} fc ON fc.entity_id = pr.id AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_prod_client} fcl ON fcl.entity_id = pr.id AND fcl.entity_type = :et AND fcl.deleted = 0 AND fcl.delta = 0
         LEFT JOIN {field_data_field_prod_direction} fdir ON fdir.entity_id = pr.id AND fdir.entity_type = :et AND fdir.deleted = 0 AND fdir.delta = 0
         LEFT JOIN {field_data_field_prod_date} fdt ON fdt.entity_id = pr.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_prod_type} ft ON ft.entity_id = pr.id AND ft.entity_type = :et AND ft.deleted = 0 AND ft.delta = 0
         LEFT JOIN {field_data_field_prod_volume} fv ON fv.entity_id = pr.id AND fv.entity_type = :et AND fv.deleted = 0 AND fv.delta = 0
         LEFT JOIN {field_data_field_prod_is_manual} fm ON fm.entity_id = pr.id AND fm.entity_type = :et AND fm.deleted = 0 AND fm.delta = 0
         WHERE pr.id > :last_id
         ORDER BY pr.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'production', ':last_id' => $lastId]
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $bundle = (string) $row->type;
        $isManual = (int) ($row->is_manual ?? 0) === 1;

        if ($bundle === 'directions') {
          $companyId = $maps['company_by_tid'][(int) ($row->comp_tid ?? 0)] ?? $ahCompanyId;
          $kpiBatch[] = [
            'metric_code' => 'production.by_directions',
            'company_id' => $companyId,
            'source_system' => $isManual ? 'manual' : 'erp',
            'record_type' => self::TYPE_MAP[(string) ($row->rec_type ?? '')] ?? 'fact',
            'period_date' => $this->tsToDate($row->date_ts),
            'dimension_type' => 'direction',
            'dimension_id' => $maps['direction'][(int) ($row->dir_tid ?? 0)] ?? 0,
            'sub_key' => '',
            'value_money' => '0.00',
            'value_money_extra' => '0.00',
            'value_units' => (string) ($row->volume ?? '0.0000'),
            'payload' => NULL,
            'updated_at' => (int) ($row->created ?? 0),
          ];

          if (count($kpiBatch) >= self::INSERT_CHUNK) {
            $this->flushInsert('puls_kpi_metric', $kpiFields, $kpiBatch);
            $total += count($kpiBatch);
            $kpiBatch = [];
          }
          continue;
        }

        $isClientsBundle = ($bundle === 'clients');
        $companyId = $isClientsBundle
          ? $ahCompanyId
          : ($maps['company_by_tid'][(int) ($row->comp_tid ?? 0)] ?? 0);

        $batch[] = [
          'domain' => $isClientsBundle ? 'prod_client' : 'prod',
          'company_id' => $companyId,
          'source_system' => 'erp',
          'record_type' => self::TYPE_MAP[(string) ($row->rec_type ?? '')] ?? 'fact',
          'record_date' => $this->tsToDate($row->date_ts),
          'client_id' => $isClientsBundle ? ($maps['client'][(int) ($row->client_tid ?? 0)] ?? 0) : 0,
          'nom_id' => 0,
          'direction_id' => 0,
          'quantity' => (string) ($row->volume ?? '0.0000'),
          'amount' => '0.00',
          'net_cost' => '0.00',
          'is_toller' => 0,
          'is_manual' => $isManual ? 1 : 0,
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_trade_production', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_trade_production', $fields, $batch);
      $total += count($batch);
    }

    if ($kpiBatch !== []) {
      $this->flushInsert('puls_kpi_metric', $kpiFields, $kpiBatch);
      $total += count($kpiBatch);
    }

    return $total;
  }

  /**
   * Миграция eck_cash_income (cash_income/accounts) -> puls_cash_flow (flow_dir='in').
   *
   * @param array<string, mixed> $maps
   */
  private function migrateCashIncome(Connection $legacy, array $maps): int {
    if (!$legacy->schema()->tableExists('eck_cash_income')) {
      return 0;
    }

    $total = 0;
    $lastId = 0;
    $batch = [];
    $fields = [
      'flow_dir', 'company_id', 'source_system', 'record_type', 'record_date',
      'client_id', 'direction_id', 'category_id', 'amount', 'is_manual',
    ];

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT ci.id, ci.type,
                fc.field_ci_company_tid AS comp_tid,
                fdt.field_ci_date_value AS date_ts,
                ft.field_ci_type_value AS rec_type,
                fcl.field_ci_client_tid AS client_tid,
                fdir.field_ci_direction_tid AS dir_tid,
                fa.field_ci_amount_value AS amount,
                fm.field_ci_is_manual_value AS is_manual
         FROM {eck_cash_income} ci
         LEFT JOIN {field_data_field_ci_company} fc ON fc.entity_id = ci.id AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_ci_date} fdt ON fdt.entity_id = ci.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_ci_type} ft ON ft.entity_id = ci.id AND ft.entity_type = :et AND ft.deleted = 0 AND ft.delta = 0
         LEFT JOIN {field_data_field_ci_client} fcl ON fcl.entity_id = ci.id AND fcl.entity_type = :et AND fcl.deleted = 0 AND fcl.delta = 0
         LEFT JOIN {field_data_field_ci_direction} fdir ON fdir.entity_id = ci.id AND fdir.entity_type = :et AND fdir.deleted = 0 AND fdir.delta = 0
         LEFT JOIN {field_data_field_ci_amount} fa ON fa.entity_id = ci.id AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0
         LEFT JOIN {field_data_field_ci_is_manual} fm ON fm.entity_id = ci.id AND fm.entity_type = :et AND fm.deleted = 0 AND fm.delta = 0
         WHERE ci.id > :last_id
         ORDER BY ci.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'cash_income', ':last_id' => $lastId]
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $src = ((string) $row->type === 'accounts') ? 'buh' : 'erp';

        $batch[] = [
          'flow_dir' => 'in',
          'company_id' => $maps['company_by_tid'][(int) ($row->comp_tid ?? 0)] ?? 0,
          'source_system' => $src,
          'record_type' => self::TYPE_MAP[trim((string) ($row->rec_type ?? ''))] ?? 'fact',
          'record_date' => $this->tsToDate($row->date_ts),
          'client_id' => $maps['client'][(int) ($row->client_tid ?? 0)] ?? 0,
          'direction_id' => $maps['direction'][(int) ($row->dir_tid ?? 0)] ?? 0,
          'category_id' => 0,
          'amount' => (string) ($row->amount ?? '0.00'),
          'is_manual' => (int) ($row->is_manual ?? 0) ? 1 : 0,
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_cash_flow', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_cash_flow', $fields, $batch);
      $total += count($batch);
    }

    return $total;
  }

  /**
   * Миграция eck_cash_outcome -> puls_cash_flow (flow_dir='out').
   *
   * @param array<string, mixed> $maps
   */
  private function migrateCashOutcome(Connection $legacy, array $maps): int {
    if (!$legacy->schema()->tableExists('eck_cash_outcome')) {
      return 0;
    }

    $total = 0;
    $lastId = 0;
    $batch = [];
    $fields = [
      'flow_dir', 'company_id', 'source_system', 'record_type', 'record_date',
      'client_id', 'direction_id', 'category_id', 'amount', 'is_manual',
    ];

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT co.id,
                fc.field_co_company_tid AS comp_tid,
                fdt.field_co_date_value AS date_ts,
                ft.field_co_type_value AS rec_type,
                fcat.field_co_category_tid AS cat_tid,
                fa.field_co_amount_value AS amount,
                fm.field_co_is_manual_value AS is_manual
         FROM {eck_cash_outcome} co
         LEFT JOIN {field_data_field_co_company} fc ON fc.entity_id = co.id AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_co_date} fdt ON fdt.entity_id = co.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_co_type} ft ON ft.entity_id = co.id AND ft.entity_type = :et AND ft.deleted = 0 AND ft.delta = 0
         LEFT JOIN {field_data_field_co_category} fcat ON fcat.entity_id = co.id AND fcat.entity_type = :et AND fcat.deleted = 0 AND fcat.delta = 0
         LEFT JOIN {field_data_field_co_amount} fa ON fa.entity_id = co.id AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0
         LEFT JOIN {field_data_field_co_is_manual} fm ON fm.entity_id = co.id AND fm.entity_type = :et AND fm.deleted = 0 AND fm.delta = 0
         WHERE co.id > :last_id
         ORDER BY co.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'cash_outcome', ':last_id' => $lastId]
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $batch[] = [
          'flow_dir' => 'out',
          'company_id' => $maps['company_by_tid'][(int) ($row->comp_tid ?? 0)] ?? 0,
          'source_system' => 'buh',
          'record_type' => self::TYPE_MAP[trim((string) ($row->rec_type ?? ''))] ?? 'fact',
          'record_date' => $this->tsToDate($row->date_ts),
          'client_id' => 0,
          'direction_id' => 0,
          'category_id' => $maps['outcome_category'][(int) ($row->cat_tid ?? 0)] ?? 0,
          'amount' => (string) ($row->amount ?? '0.00'),
          'is_manual' => (int) ($row->is_manual ?? 0) ? 1 : 0,
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_cash_flow', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_cash_flow', $fields, $batch);
      $total += count($batch);
    }

    return $total;
  }

  /**
   * Выполняет пакетную вставку в указанную таблицу.
   *
   * @param array<int, string> $fields
   * @param array<int, array<string, mixed>> $batch
   */
  private function flushInsert(string $table, array $fields, array $batch): void {
    $insert = $this->database->insert($table)->fields($fields);
    foreach ($batch as $row) {
      $insert->values($row);
    }
    $insert->execute();
  }

  /**
   * Преобразует unix-метку Drupal 7 строго по UTC в YYYY-MM-DD (или '').
   */
  private function tsToDate(mixed $ts): string {
    $intTs = (int) ($ts ?? 0);
    return $intTs > 0 ? gmdate('Y-m-d', $intTs) : '';
  }

  /**
   * Безопасно обрезает UTF-8 строку под размер колонки БД.
   */
  private function trunc(string $value, int $max): string {
    return mb_strlen($value, 'UTF-8') > $max ? mb_substr($value, 0, $max, 'UTF-8') : $value;
  }

}
