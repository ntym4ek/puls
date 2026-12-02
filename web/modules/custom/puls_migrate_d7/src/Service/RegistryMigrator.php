<?php

declare(strict_types=1);

namespace Drupal\puls_migrate_d7\Service;

use Drupal\Core\Database\Connection;
use Drupal\puls_storage\Repository\CompanyRepository;

//<editor-fold defaultstate="collapsed" desc="Описание: мигратор специализированных операционных реестров D7 -> Puls">
// Назначение: переносит первичные реестры без искажения сумм и связей:
// 1) puls_debt_realization (ДЗ по УПД);
// 2) puls_bank_doc (82 400+ банковских выписок пакетно);
// 3) puls_remains (партионные складские остатки ТД);
// 4) puls_currency_rate (курсы валют) и puls_analog_price (цены КНР);
// 5) puls_registration + puls_registration_nom + puls_registration_culture (плоские СЗР без ContentEntity).
// Таблица puls_kiosk_token при перезапуске никогда не очищается.
//</editor-fold>

/**
 * Сервис миграции операционных реестров из Drupal 7 в плоские таблицы Puls.
 */
final class RegistryMigrator {

  private const READ_CHUNK = 2000;
  private const INSERT_CHUNK = 1000;

  public function __construct(
    private readonly Connection $database,
    private readonly CompanyRepository $companyRepository,
  ) {}

  /**
   * Переносит все операционные реестры (сохраняя puls_kiosk_token нетронутой).
   *
   * @param array<string, mixed> $maps
   *   Карты соответствия справочников от DictionaryMigrator.
   *
   * @return array<string, mixed>
   */
  public function migrate(Connection $legacy, array $maps): array {
    $started = microtime(TRUE);

    // Очищаем строго вне транзакции только переносимые реестры (puls_kiosk_token не трогаем).
    foreach ([
      'puls_registration_culture',
      'puls_registration_nom',
      'puls_registration',
      'puls_analog_price',
      'puls_currency_rate',
      'puls_remains',
      'puls_bank_doc',
      'puls_debt_realization',
    ] as $table) {
      $this->database->truncate($table)->execute();
    }

    $counts = [
      'debt_realization' => $this->migrateDebtRealization($legacy, $maps),
      'bank_doc' => $this->migrateBankDocs($legacy, $maps),
      'remains' => $this->migrateRemains($legacy, $maps),
      'currency_rate' => $this->migrateCurrencyRates($legacy, $maps),
      'analog_price' => $this->migrateAnalogPrices($legacy, $maps),
    ];

    $regStats = $this->migrateRegistrations($legacy, $maps);
    $counts['registration'] = $regStats['registrations'];
    $counts['registration_nom'] = $regStats['noms'];
    $counts['registration_culture'] = $regStats['cultures'];

    return [
      'counts' => $counts,
      'elapsed_sec' => round(microtime(TRUE) - $started, 2),
    ];
  }

  /**
   * Миграция eck_debt_realization -> puls_debt_realization.
   *
   * @param array<string, mixed> $maps
   */
  private function migrateDebtRealization(Connection $legacy, array $maps): int {
    if (!$legacy->schema()->tableExists('eck_debt_realization')) {
      return 0;
    }

    $total = 0;
    $lastId = 0;
    $batch = [];
    $fields = [
      'company_id', 'client_id', 'contract_num', 'contract_date', 'order_num', 'order_date',
      'doc_1c_id', 'doc_num', 'doc_date', 'due_date', 'doc_amount', 'debt_amount',
      'in_legal', 'imported_at',
    ];

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT dr.id, dr.created,
                fc.field_dr_company_tid AS comp_tid,
                fcl.field_dr_client_tid AS client_tid,
                fcn.field_dr_contract_num_value AS contract_num,
                fcd.field_dr_contract_date_value AS contract_date,
                fon.field_dr_order_num_value AS order_num,
                fod.field_dr_order_date_value AS order_date,
                fd1c.field_dr_doc_1c_id_value AS doc_1c_id,
                fdn.field_dr_doc_num_value AS doc_num,
                fdd.field_dr_doc_date_value AS doc_date,
                fdue.field_dr_due_date_value AS due_date,
                fda.field_dr_doc_amount_value AS doc_amount,
                fdba.field_dr_debt_amount_value AS debt_amount,
                fil.field_dr_in_legal_value AS in_legal
         FROM {eck_debt_realization} dr
         LEFT JOIN {field_data_field_dr_company} fc ON fc.entity_id = dr.id AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_dr_client} fcl ON fcl.entity_id = dr.id AND fcl.entity_type = :et AND fcl.deleted = 0 AND fcl.delta = 0
         LEFT JOIN {field_data_field_dr_contract_num} fcn ON fcn.entity_id = dr.id AND fcn.entity_type = :et AND fcn.deleted = 0 AND fcn.delta = 0
         LEFT JOIN {field_data_field_dr_contract_date} fcd ON fcd.entity_id = dr.id AND fcd.entity_type = :et AND fcd.deleted = 0 AND fcd.delta = 0
         LEFT JOIN {field_data_field_dr_order_num} fon ON fon.entity_id = dr.id AND fon.entity_type = :et AND fon.deleted = 0 AND fon.delta = 0
         LEFT JOIN {field_data_field_dr_order_date} fod ON fod.entity_id = dr.id AND fod.entity_type = :et AND fod.deleted = 0 AND fod.delta = 0
         LEFT JOIN {field_data_field_dr_doc_1c_id} fd1c ON fd1c.entity_id = dr.id AND fd1c.entity_type = :et AND fd1c.deleted = 0 AND fd1c.delta = 0
         LEFT JOIN {field_data_field_dr_doc_num} fdn ON fdn.entity_id = dr.id AND fdn.entity_type = :et AND fdn.deleted = 0 AND fdn.delta = 0
         LEFT JOIN {field_data_field_dr_doc_date} fdd ON fdd.entity_id = dr.id AND fdd.entity_type = :et AND fdd.deleted = 0 AND fdd.delta = 0
         LEFT JOIN {field_data_field_dr_due_date} fdue ON fdue.entity_id = dr.id AND fdue.entity_type = :et AND fdue.deleted = 0 AND fdue.delta = 0
         LEFT JOIN {field_data_field_dr_doc_amount} fda ON fda.entity_id = dr.id AND fda.entity_type = :et AND fda.deleted = 0 AND fda.delta = 0
         LEFT JOIN {field_data_field_dr_debt_amount} fdba ON fdba.entity_id = dr.id AND fdba.entity_type = :et AND fdba.deleted = 0 AND fdba.delta = 0
         LEFT JOIN {field_data_field_dr_in_legal} fil ON fil.entity_id = dr.id AND fil.entity_type = :et AND fil.deleted = 0 AND fil.delta = 0
         WHERE dr.id > :last_id
         ORDER BY dr.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'debt_realization', ':last_id' => $lastId]
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $batch[] = [
          'company_id' => $maps['company_by_tid'][(int) ($row->comp_tid ?? 0)] ?? 0,
          'client_id' => $maps['client'][(int) ($row->client_tid ?? 0)] ?? 0,
          'contract_num' => $this->trunc(trim((string) ($row->contract_num ?? '')), 128),
          'contract_date' => $this->tsToNullableDate($row->contract_date),
          'order_num' => $this->trunc(trim((string) ($row->order_num ?? '')), 128),
          'order_date' => $this->tsToNullableDate($row->order_date),
          'doc_1c_id' => $this->trunc(trim((string) ($row->doc_1c_id ?? '')), 64),
          'doc_num' => $this->trunc(trim((string) ($row->doc_num ?? '')), 128),
          'doc_date' => $this->tsToNullableDate($row->doc_date),
          'due_date' => $this->tsToNullableDate($row->due_date),
          'doc_amount' => (string) ($row->doc_amount ?? '0.00'),
          'debt_amount' => (string) ($row->debt_amount ?? '0.00'),
          'in_legal' => (int) ($row->in_legal ?? 0) ? 1 : 0,
          'imported_at' => (int) ($row->created ?? 0),
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_debt_realization', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_debt_realization', $fields, $batch);
      $total += count($batch);
    }

    return $total;
  }

  /**
   * Миграция eck_bank_doc (82 400+ записей) -> puls_bank_doc.
   *
   * @param array<string, mixed> $maps
   */
  private function migrateBankDocs(Connection $legacy, array $maps): int {
    if (!$legacy->schema()->tableExists('eck_bank_doc')) {
      return 0;
    }

    $total = 0;
    $lastId = 0;
    $batch = [];
    $fields = [
      'company_name', 'company_id', 'doc_type', 'doc_date', 'doc_timestamp',
      'is_balance', 'income', 'outcome', 'agent', 'purpose',
    ];

    $this->companyRepository->resetCache();

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT bd.id,
                fc.field_bd_company_value AS comp_name,
                ft.field_bd_type_value AS doc_type,
                fdt.field_bd_datetime_value AS doc_ts,
                fin.field_bd_income_value AS income,
                fout.field_bd_outcome_value AS outcome,
                fag.field_bd_agent_value AS agent,
                fpur.field_bd_purpose_value AS purpose
         FROM {eck_bank_doc} bd
         LEFT JOIN {field_data_field_bd_company} fc ON fc.entity_id = bd.id AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_bd_type} ft ON ft.entity_id = bd.id AND ft.entity_type = :et AND ft.deleted = 0 AND ft.delta = 0
         LEFT JOIN {field_data_field_bd_datetime} fdt ON fdt.entity_id = bd.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_bd_income} fin ON fin.entity_id = bd.id AND fin.entity_type = :et AND fin.deleted = 0 AND fin.delta = 0
         LEFT JOIN {field_data_field_bd_outcome} fout ON fout.entity_id = bd.id AND fout.entity_type = :et AND fout.deleted = 0 AND fout.delta = 0
         LEFT JOIN {field_data_field_bd_agent} fag ON fag.entity_id = bd.id AND fag.entity_type = :et AND fag.deleted = 0 AND fag.delta = 0
         LEFT JOIN {field_data_field_bd_purpose} fpur ON fpur.entity_id = bd.id AND fpur.entity_type = :et AND fpur.deleted = 0 AND fpur.delta = 0
         WHERE bd.id > :last_id
         ORDER BY bd.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'bank_doc', ':last_id' => $lastId]
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $companyName = trim((string) ($row->comp_name ?? ''));
        $resolved = $companyName !== '' ? $this->companyRepository->resolveByName($companyName) : NULL;
        $purpose = (string) ($row->purpose ?? '');
        $docTs = (int) ($row->doc_ts ?? 0);

        $batch[] = [
          'company_name' => $this->trunc($resolved ? (string) $resolved->name : $companyName, 191),
          'company_id' => $resolved ? (int) $resolved->id : 0,
          'doc_type' => (int) ($row->doc_type ?? 2),
          'doc_date' => $docTs > 0 ? gmdate('Y-m-d', $docTs) : '',
          'doc_timestamp' => $docTs,
          'is_balance' => in_array(trim($purpose), ['balance', 'balance2'], TRUE) ? 1 : 0,
          'income' => (string) ($row->income ?? '0.00'),
          'outcome' => (string) ($row->outcome ?? '0.00'),
          'agent' => $this->trunc(trim((string) ($row->agent ?? '')), 255),
          'purpose' => $purpose,
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_bank_doc', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_bank_doc', $fields, $batch);
      $total += count($batch);
    }

    return $total;
  }

  /**
   * Миграция последнего актуального среза eck_remains (type='remains') -> puls_remains.
   *
   * @param array<string, mixed> $maps
   */
  private function migrateRemains(Connection $legacy, array $maps): int {
    $legacySchema = $legacy->schema();
    if (!$legacySchema->tableExists('eck_remains') || !$legacySchema->tableExists('field_data_field_rm_date')) {
      return 0;
    }

    // Берём только последнюю дату среза остатков, не перенося многолетнюю историю.
    $maxDateTs = (int) ($legacy->query(
      'SELECT MAX(fdt.field_rm_date_value)
       FROM {eck_remains} r
       INNER JOIN {field_data_field_rm_date} fdt ON fdt.entity_id = r.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
       WHERE r.type = :bundle',
      [':et' => 'remains', ':bundle' => 'remains']
    )->fetchField() ?: 0);

    if ($maxDateTs <= 0) {
      return 0;
    }

    $hasNom1 = $legacySchema->tableExists('field_data_field_rm_nomenclature');
    $hasNom2 = $legacySchema->tableExists('field_data_field_rm_nomenklatura');

    $nom1Select = $hasNom1 ? 'fn1.field_rm_nomenclature_tid AS nom_tid1' : '0 AS nom_tid1';
    $nom2Select = $hasNom2 ? 'fn2.field_rm_nomenklatura_tid AS nom_tid2' : '0 AS nom_tid2';
    $nom1Join = $hasNom1
      ? 'LEFT JOIN {field_data_field_rm_nomenclature} fn1 ON fn1.entity_id = r.id AND fn1.entity_type = :et AND fn1.deleted = 0 AND fn1.delta = 0'
      : '';
    $nom2Join = $hasNom2
      ? 'LEFT JOIN {field_data_field_rm_nomenklatura} fn2 ON fn2.entity_id = r.id AND fn2.entity_type = :et AND fn2.deleted = 0 AND fn2.delta = 0'
      : '';

    $tdCompanyId = $maps['company_by_code']['td'] ?? 0;
    $total = 0;
    $lastId = 0;
    $batch = [];
    $fields = [
      'company_id', 'record_date', 'exp_date', 'warehouse_id', 'nom_id', 'quantity', 'price',
    ];

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT r.id,
                fc.field_rm_company_tid AS comp_tid,
                fdt.field_rm_date_value AS date_ts,
                fexp.field_rm_date_exp_value AS exp_ts,
                fw.field_rm_warehouse_tid AS wh_tid,
                ' . $nom1Select . ',
                ' . $nom2Select . ',
                fq.field_rm_quantity_value AS qty,
                fp.field_rm_price_value AS price
         FROM {eck_remains} r
         INNER JOIN {field_data_field_rm_date} fdt ON fdt.entity_id = r.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0 AND fdt.field_rm_date_value = :max_date_ts
         LEFT JOIN {field_data_field_rm_company} fc ON fc.entity_id = r.id AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_rm_date_exp} fexp ON fexp.entity_id = r.id AND fexp.entity_type = :et AND fexp.deleted = 0 AND fexp.delta = 0
         LEFT JOIN {field_data_field_rm_warehouse} fw ON fw.entity_id = r.id AND fw.entity_type = :et AND fw.deleted = 0 AND fw.delta = 0
         ' . $nom1Join . '
         ' . $nom2Join . '
         LEFT JOIN {field_data_field_rm_quantity} fq ON fq.entity_id = r.id AND fq.entity_type = :et AND fq.deleted = 0 AND fq.delta = 0
         LEFT JOIN {field_data_field_rm_price} fp ON fp.entity_id = r.id AND fp.entity_type = :et AND fp.deleted = 0 AND fp.delta = 0
         WHERE r.type = :bundle AND r.id > :last_id
         ORDER BY r.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'remains', ':bundle' => 'remains', ':max_date_ts' => $maxDateTs, ':last_id' => $lastId]
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $rawNomTid = (int) ($row->nom_tid1 ?: ($row->nom_tid2 ?? 0));
        $compId = (int) ($row->comp_tid ?? 0) > 0
          ? ($maps['company_by_tid'][(int) $row->comp_tid] ?? $tdCompanyId)
          : $tdCompanyId;

        $batch[] = [
          'company_id' => $compId,
          'record_date' => ($ts = (int) ($row->date_ts ?? 0)) > 0 ? gmdate('Y-m-d', $ts) : '',
          'exp_date' => $this->tsToSanitizedExpDate($row->exp_ts),
          'warehouse_id' => $maps['warehouse'][(int) ($row->wh_tid ?? 0)] ?? 0,
          'nom_id' => $maps['nomenclature'][$rawNomTid] ?? 0,
          'quantity' => (string) ($row->qty ?? '0.0000'),
          'price' => (string) ($row->price ?? '0.00'),
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_remains', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_remains', $fields, $batch);
      $total += count($batch);
    }

    return $total;
  }

  /**
   * Миграция eck_currency_rate -> puls_currency_rate.
   *
   * @param array<string, mixed> $maps
   */
  private function migrateCurrencyRates(Connection $legacy, array $maps): int {
    if (!$legacy->schema()->tableExists('eck_currency_rate')) {
      return 0;
    }

    $rows = $legacy->query(
      'SELECT cr.id,
              fdt.field_cr_date_value AS date_ts,
              fcur.field_cr_currency_tid AS curr_tid,
              fr.field_cr_rate_value AS rate
       FROM {eck_currency_rate} cr
       LEFT JOIN {field_data_field_cr_date} fdt ON fdt.entity_id = cr.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
       LEFT JOIN {field_data_field_cr_currency} fcur ON fcur.entity_id = cr.id AND fcur.entity_type = :et AND fcur.deleted = 0 AND fcur.delta = 0
       LEFT JOIN {field_data_field_cr_rate} fr ON fr.entity_id = cr.id AND fr.entity_type = :et AND fr.deleted = 0 AND fr.delta = 0
       ORDER BY cr.id ASC',
      [':et' => 'currency_rate']
    )->fetchAll();

    $deduped = [];
    foreach ($rows as $row) {
      $ts = (int) ($row->date_ts ?? 0);
      $rateDate = $ts > 0 ? gmdate('Y-m-d', $ts) : '';
      $currId = $maps['currency'][(int) ($row->curr_tid ?? 0)] ?? 0;
      $key = $rateDate . ':' . $currId;
      $deduped[$key] = [
        'rate_date' => $rateDate,
        'currency_id' => $currId,
        'rate' => (string) ($row->rate ?? '0.000000'),
      ];
    }

    if ($deduped === []) {
      return 0;
    }

    $fields = ['rate_date', 'currency_id', 'rate'];
    foreach (array_chunk(array_values($deduped), self::INSERT_CHUNK) as $chunk) {
      $this->flushInsert('puls_currency_rate', $fields, $chunk);
    }

    return count($deduped);
  }

  /**
   * Миграция eck_analog_price -> puls_analog_price.
   *
   * @param array<string, mixed> $maps
   */
  private function migrateAnalogPrices(Connection $legacy, array $maps): int {
    if (!$legacy->schema()->tableExists('eck_analog_price')) {
      return 0;
    }

    $total = 0;
    $lastId = 0;
    $batch = [];
    $fields = [
      'doc_1c_id', 'record_date', 'nom_id', 'manufacturer', 'price',
      'delivery_china', 'customs_tax', 'delivery_russia',
    ];

    while (TRUE) {
      $rows = $legacy->query(
        'SELECT ap.id,
                fd1c.field_ap_doc_1c_id_value AS doc_1c_id,
                fdt.field_ap_date_value AS date_ts,
                fn1.field_ap_nomenklatura_tid AS nom_tid1,
                fn2.field_ap_nom_td_tid AS nom_tid2,
                fm.field_ap_manufacturer_value AS manufacturer,
                fp.field_ap_price_value AS price,
                fdc.field_ap_delivery_china_value AS delivery_china,
                fct.field_ap_customs_tax_value AS customs_tax,
                fdr.field_ap_delivery_russia_value AS delivery_russia
         FROM {eck_analog_price} ap
         LEFT JOIN {field_data_field_ap_doc_1c_id} fd1c ON fd1c.entity_id = ap.id AND fd1c.entity_type = :et AND fd1c.deleted = 0 AND fd1c.delta = 0
         LEFT JOIN {field_data_field_ap_date} fdt ON fdt.entity_id = ap.id AND fdt.entity_type = :et AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_ap_nomenklatura} fn1 ON fn1.entity_id = ap.id AND fn1.entity_type = :et AND fn1.deleted = 0 AND fn1.delta = 0
         LEFT JOIN {field_data_field_ap_nom_td} fn2 ON fn2.entity_id = ap.id AND fn2.entity_type = :et AND fn2.deleted = 0 AND fn2.delta = 0
         LEFT JOIN {field_data_field_ap_manufacturer} fm ON fm.entity_id = ap.id AND fm.entity_type = :et AND fm.deleted = 0 AND fm.delta = 0
         LEFT JOIN {field_data_field_ap_price} fp ON fp.entity_id = ap.id AND fp.entity_type = :et AND fp.deleted = 0 AND fp.delta = 0
         LEFT JOIN {field_data_field_ap_delivery_china} fdc ON fdc.entity_id = ap.id AND fdc.entity_type = :et AND fdc.deleted = 0 AND fdc.delta = 0
         LEFT JOIN {field_data_field_ap_customs_tax} fct ON fct.entity_id = ap.id AND fct.entity_type = :et AND fct.deleted = 0 AND fct.delta = 0
         LEFT JOIN {field_data_field_ap_delivery_russia} fdr ON fdr.entity_id = ap.id AND fdr.entity_type = :et AND fdr.deleted = 0 AND fdr.delta = 0
         WHERE ap.id > :last_id
         ORDER BY ap.id ASC
         LIMIT ' . self::READ_CHUNK,
        [':et' => 'analog_price', ':last_id' => $lastId]
      )->fetchAll();

      if ($rows === []) {
        break;
      }

      foreach ($rows as $row) {
        $lastId = (int) $row->id;
        $rawNomTid = (int) ($row->nom_tid1 ?: ($row->nom_tid2 ?? 0));
        $ts = (int) ($row->date_ts ?? 0);

        $batch[] = [
          'doc_1c_id' => $this->trunc(trim((string) ($row->doc_1c_id ?? '')), 64),
          'record_date' => $ts > 0 ? gmdate('Y-m-d', $ts) : '',
          'nom_id' => $maps['nomenclature'][$rawNomTid] ?? 0,
          'manufacturer' => $this->trunc(trim((string) ($row->manufacturer ?? '')), 255),
          'price' => (string) ($row->price ?? '0.0000'),
          'delivery_china' => (string) ($row->delivery_china ?? '0.0000'),
          'customs_tax' => (string) ($row->customs_tax ?? '0.0000'),
          'delivery_russia' => (string) ($row->delivery_russia ?? '0.0000'),
        ];

        if (count($batch) >= self::INSERT_CHUNK) {
          $this->flushInsert('puls_analog_price', $fields, $batch);
          $total += count($batch);
          $batch = [];
        }
      }
    }

    if ($batch !== []) {
      $this->flushInsert('puls_analog_price', $fields, $batch);
      $total += count($batch);
    }

    return $total;
  }

  /**
   * Миграция eck_registration в плоские таблицы puls_registration (+ номенклатура и культуры).
   *
   * @param array<string, mixed> $maps
   *
   * @return array{registrations: int, noms: int, cultures: int}
   */
  private function migrateRegistrations(Connection $legacy, array $maps): array {
    if (!$legacy->schema()->tableExists('eck_registration')) {
      return ['registrations' => 0, 'noms' => 0, 'cultures' => 0];
    }

    $rows = $legacy->query(
      'SELECT r.id,
              f1c.field_1c_id_value AS ext_id,
              fbase.field_r_base_cert_target_id AS base_legacy_id,
              ftype.field_r_type_value AS reg_type,
              fcert.field_r_cert_number_value AS cert_number,
              fnum.field_r_number_value AS reg_number,
              fdr.field_date_range_value AS date_from,
              fdr.field_date_range_value2 AS date_to,
              COALESCE(fs.field_status_value, 0) AS status
       FROM {eck_registration} r
       LEFT JOIN {field_data_field_1c_id} f1c ON f1c.entity_id = r.id AND f1c.entity_type = :et AND f1c.deleted = 0 AND f1c.delta = 0
       LEFT JOIN {field_data_field_r_base_cert} fbase ON fbase.entity_id = r.id AND fbase.entity_type = :et AND fbase.deleted = 0 AND fbase.delta = 0
       LEFT JOIN {field_data_field_r_type} ftype ON ftype.entity_id = r.id AND ftype.entity_type = :et AND ftype.deleted = 0 AND ftype.delta = 0
       LEFT JOIN {field_data_field_r_cert_number} fcert ON fcert.entity_id = r.id AND fcert.entity_type = :et AND fcert.deleted = 0 AND fcert.delta = 0
       LEFT JOIN {field_data_field_r_number} fnum ON fnum.entity_id = r.id AND fnum.entity_type = :et AND fnum.deleted = 0 AND fnum.delta = 0
       LEFT JOIN {field_data_field_date_range} fdr ON fdr.entity_id = r.id AND fdr.entity_type = :et AND fdr.deleted = 0 AND fdr.delta = 0
       LEFT JOIN {field_data_field_status} fs ON fs.entity_id = r.id AND fs.entity_type = :et AND fs.deleted = 0 AND fs.delta = 0
       ORDER BY r.id ASC',
      [':et' => 'registration']
    )->fetchAll();

    // Проход 1: вставка регистраций с сохранением карты old_id -> new_id.
    $regMap = [];
    $baseLinks = [];
    foreach ($rows as $row) {
      $oldId = (int) $row->id;
      $regType = trim((string) ($row->reg_type ?? ''));
      if ($regType === '') {
        $regType = 'base';
      }

      $newId = (int) $this->database->insert('puls_registration')
        ->fields([
          'external_id' => $this->trunc(trim((string) ($row->ext_id ?? '')), 64),
          'base_reg_id' => 0,
          'reg_type' => $this->trunc($regType, 16),
          'cert_number' => $this->trunc(trim((string) ($row->cert_number ?? '')), 128),
          'reg_number' => $this->trunc(trim((string) ($row->reg_number ?? '')), 128),
          'date_from' => $this->tsToNullableDate($row->date_from),
          'date_to' => $this->tsToNullableDate($row->date_to),
          'status' => (int) $row->status,
          'legacy_id' => $oldId,
        ])
        ->execute();
      $regMap[$oldId] = $newId;

      if ((int) ($row->base_legacy_id ?? 0) > 0) {
        $baseLinks[$newId] = (int) $row->base_legacy_id;
      }
    }

    // Проход 2: разрешение самоссылки base_reg_id на базовое свидетельство.
    foreach ($baseLinks as $newId => $oldBaseId) {
      if (isset($regMap[$oldBaseId])) {
        $this->database->update('puls_registration')
          ->fields(['base_reg_id' => $regMap[$oldBaseId]])
          ->condition('id', $newId)
          ->execute();
      }
    }

    // Проход 3а: связи с номенклатурой (объединение field_r_nomenklaturas и field_nomenklaturas_td с дедупликацией).
    $nomLinks = [];
    $nomSources = [
      ['table' => 'field_data_field_r_nomenklaturas', 'col' => 'field_r_nomenklaturas_tid'],
      ['table' => 'field_data_field_nomenklaturas_td', 'col' => 'field_nomenklaturas_td_tid'],
    ];
    foreach ($nomSources as $src) {
      if (!$legacy->schema()->tableExists($src['table'])) {
        continue;
      }
      $links = $legacy->query(
        'SELECT entity_id, ' . $src['col'] . ' AS nom_tid FROM {' . $src['table'] . '} WHERE entity_type = :et AND deleted = 0',
        [':et' => 'registration']
      )->fetchAll();
      foreach ($links as $link) {
        $regId = $regMap[(int) $link->entity_id] ?? 0;
        $nomId = $maps['nomenclature'][(int) $link->nom_tid] ?? 0;
        if ($regId > 0 && $nomId > 0) {
          $nomLinks[$regId . ':' . $nomId] = ['reg_id' => $regId, 'nom_id' => $nomId];
        }
      }
    }
    if ($nomLinks !== []) {
      foreach (array_chunk(array_values($nomLinks), self::INSERT_CHUNK) as $chunk) {
        $this->flushInsert('puls_registration_nom', ['reg_id', 'nom_id'], $chunk);
      }
    }

    // Проход 3б: связи с культурами.
    $cultureLinks = [];
    if ($legacy->schema()->tableExists('field_data_field_cultures')) {
      $links = $legacy->query(
        'SELECT entity_id, field_cultures_tid AS culture_tid FROM {field_data_field_cultures} WHERE entity_type = :et AND deleted = 0',
        [':et' => 'registration']
      )->fetchAll();
      foreach ($links as $link) {
        $regId = $regMap[(int) $link->entity_id] ?? 0;
        $cultureId = $maps['culture'][(int) $link->culture_tid] ?? 0;
        if ($regId > 0 && $cultureId > 0) {
          $cultureLinks[$regId . ':' . $cultureId] = ['reg_id' => $regId, 'culture_id' => $cultureId];
        }
      }
    }
    if ($cultureLinks !== []) {
      foreach (array_chunk(array_values($cultureLinks), self::INSERT_CHUNK) as $chunk) {
        $this->flushInsert('puls_registration_culture', ['reg_id', 'culture_id'], $chunk);
      }
    }

    return [
      'registrations' => count($regMap),
      'noms' => count($nomLinks),
      'cultures' => count($cultureLinks),
    ];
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
   * Преобразует unix-метку срока годности в YYYY-MM-DD, отсекая битые даты 1С (вне 1990..2050).
   */
  private function tsToSanitizedExpDate(mixed $ts): ?string {
    $date = $this->tsToNullableDate($ts);
    if ($date === NULL || $date < '1990-01-01' || $date > '2050-12-31') {
      return NULL;
    }
    return $date;
  }

  /**
   * Преобразует unix-метку Drupal 7 строго по UTC в YYYY-MM-DD (или NULL).
   */
  private function tsToNullableDate(mixed $ts): ?string {
    $intTs = (int) ($ts ?? 0);
    return $intTs > 0 ? gmdate('Y-m-d', $intTs) : NULL;
  }

  /**
   * Безопасно обрезает UTF-8 строку под размер колонки БД.
   */
  private function trunc(string $value, int $max): string {
    return mb_strlen($value, 'UTF-8') > $max ? mb_substr($value, 0, $max, 'UTF-8') : $value;
  }

}
