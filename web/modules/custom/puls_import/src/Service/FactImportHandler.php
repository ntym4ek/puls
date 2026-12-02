<?php

declare(strict_types=1);

namespace Drupal\puls_import\Service;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: обработчик импорта аналитических витрин фактов (вторая очередь)">
// Назначение: переносит выгрузки 1С в три аналитические витрины Puls:
// - puls_kpi_metric (выручка бух, кредиты и задолженность, краткие остатки);
// - puls_cash_flow (приход и расход ДС с защитой ручного ввода is_manual = 1);
// - puls_trade_production (отгрузки ERP/Бух, контракты, выпуск производства с защитой is_manual = 1).
//</editor-fold>

/**
 * Обработчик потоков аналитических фактов второй очереди 1С-импорта.
 */
final class FactImportHandler {

  private const DEBT_KIND_METRIC = [
    '1' => 'debt.debitor',
    '2' => 'debt.creditor',
    '3' => 'debt.credit',
    '4' => 'debt.loan',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly ImportDataHelper $helper,
  ) {}

  /**
   * Импорт бухгалтерской выручки (scrum_revenue*.json -> puls_kpi_metric).
   *
   * @param array<string, mixed> $payload
   */
  public function importRevenue(array $payload): int {
    $company = $this->helper->resolveCompanyByCode((string) ($payload['company'] ?? ''));
    $bounds = $this->helper->resolveMonthBounds($payload['month'] ?? '');
    $items = $payload['load'] ?? [];
    if (!$company || !$bounds || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверные данные или компания для импорта выручки.');
    }

    $companyId = (int) $company->id;
    $rows = [];
    foreach ($items as $item) {
      $date = $this->helper->parseDate($item['date'] ?? '');
      if (!$date) {
        continue;
      }
      $rows[] = [
        'metric_code' => 'revenue.buh',
        'company_id' => $companyId,
        'source_system' => 'buh',
        'record_type' => 'fact',
        'period_date' => $date,
        'dimension_type' => 'revenue_type',
        'dimension_id' => 0,
        'sub_key' => mb_substr(trim((string) ($item['type_revenue'] ?? '')), 0, 191),
        'value_money' => number_format($this->helper->parseNumber($item['sum'] ?? 0), 2, '.', ''),
        'value_money_extra' => '0.00',
        'value_units' => '0.0000',
        'payload' => NULL,
        'updated_at' => time(),
      ];
    }

    if ($rows === []) {
      throw new \RuntimeException('В файле выручки не найдено ни одной валидной строки.');
    }

    $this->database->delete('puls_kpi_metric')
      ->condition('metric_code', 'revenue.buh')
      ->condition('company_id', $companyId)
      ->condition('period_date', $bounds['start'], '>=')
      ->condition('period_date', $bounds['next'], '<')
      ->execute();

    $this->insertBatch('puls_kpi_metric', array_keys($rows[0]), $rows);
    return count($rows);
  }

  /**
   * Импорт прихода ДС (scrum_cash_income_*.json -> puls_cash_flow).
   *
   * @param array<string, mixed> $payload
   */
  public function importCashIncome(array $payload): int {
    $company = $this->helper->resolveCompanyByInn((string) ($payload['inn'] ?? ''));
    $bounds = $this->helper->resolveMonthBounds($payload['month'] ?? '');
    $recordType = $this->helper->resolveRecordType($payload['type'] ?? '', '');
    $items = $payload['load'] ?? [];
    if (!$company || !$bounds || $recordType === '' || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверный формат файла прихода ДС.');
    }

    $companyId = (int) $company->id;
    $rows = [];
    foreach ($items as $item) {
      $date = $this->helper->parseDate($item['date'] ?? '') ?? $bounds['start'];
      $clientId = !empty($item['client_id'])
        ? $this->helper->resolveOrCreateClientId($companyId, (string) $item['client_id'])
        : 0;
      $dirId = !empty($item['direction_id'])
        ? $this->helper->resolveOrCreateDirectionId((string) $item['direction_id'])
        : 0;

      $rows[] = [
        'flow_dir' => 'in',
        'company_id' => $companyId,
        'source_system' => 'erp',
        'record_type' => $recordType,
        'record_date' => $date,
        'client_id' => $clientId,
        'direction_id' => $dirId,
        'category_id' => 0,
        'amount' => number_format($this->helper->parseNumber($item['amount'] ?? 0), 2, '.', ''),
        'is_manual' => 0,
      ];
    }

    $this->database->delete('puls_cash_flow')
      ->condition('flow_dir', 'in')
      ->condition('company_id', $companyId)
      ->condition('record_type', $recordType)
      ->condition('is_manual', 0)
      ->condition('record_date', $bounds['start'], '>=')
      ->condition('record_date', $bounds['next'], '<')
      ->execute();

    $this->insertBatch('puls_cash_flow', array_keys($rows[0]), $rows);
    return count($rows);
  }

  /**
   * Импорт расхода ДС (scrum_cash_outcome_*.json -> puls_cash_flow).
   *
   * @param array<string, mixed> $payload
   */
  public function importCashOutcome(array $payload): int {
    $company = $this->helper->resolveCompanyByInn((string) ($payload['company_inn'] ?? ''));
    $bounds = $this->helper->resolveMonthBounds($payload['month'] ?? '');
    $recordType = $this->helper->resolveRecordType($payload['type'] ?? '', '');
    $items = $payload['load'] ?? [];
    if (!$company || !$bounds || $recordType === '' || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверный формат файла расхода ДС.');
    }

    $companyId = (int) $company->id;
    $rows = [];
    foreach ($items as $item) {
      $date = $this->helper->parseDate($item['date'] ?? '') ?? $bounds['start'];
      $catId = !empty($item['category_id'])
        ? $this->helper->resolveOrCreateOutcomeCategoryId((string) $item['category_id'], $companyId)
        : 0;

      $rows[] = [
        'flow_dir' => 'out',
        'company_id' => $companyId,
        'source_system' => 'buh',
        'record_type' => $recordType,
        'record_date' => $date,
        'client_id' => 0,
        'direction_id' => 0,
        'category_id' => $catId,
        'amount' => number_format($this->helper->parseNumber($item['amount'] ?? 0), 2, '.', ''),
        'is_manual' => 0,
      ];
    }

    $this->database->delete('puls_cash_flow')
      ->condition('flow_dir', 'out')
      ->condition('company_id', $companyId)
      ->condition('record_type', $recordType)
      ->condition('is_manual', 0)
      ->condition('record_date', $bounds['start'], '>=')
      ->condition('record_date', $bounds['next'], '<')
      ->execute();

    $this->insertBatch('puls_cash_flow', array_keys($rows[0]), $rows);
    return count($rows);
  }

  /**
   * Импорт сводной задолженности и кредитов (scrum_debt_*.json -> puls_kpi_metric).
   *
   * @param array<string, mixed> $payload
   */
  public function importDebt(array $payload): int {
    $company = $this->helper->resolveCompanyByInn((string) ($payload['company_inn'] ?? ''));
    $bounds = $this->helper->resolveMonthBounds($payload['month'] ?? '');
    $items = $payload['load'] ?? [];
    if (!$company || !$bounds || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверный формат файла задолженностей и кредитов.');
    }

    $companyId = (int) $company->id;
    $sourceRaw = strtolower(trim((string) ($payload['source'] ?? '')));
    $source = $sourceRaw !== '' ? mb_substr($sourceRaw, 0, 16) : 'buh';

    $rows = [];
    foreach ($items as $item) {
      $metricCode = self::DEBT_KIND_METRIC[(string) ($item['type'] ?? '')] ?? 'debt.debitor';
      $rows[] = [
        'metric_code' => $metricCode,
        'company_id' => $companyId,
        'source_system' => $source,
        'record_type' => 'fact',
        'period_date' => $bounds['start'],
        'dimension_type' => 'debt_category',
        'dimension_id' => (int) ($item['category'] ?? 0),
        'sub_key' => mb_substr(trim((string) ($item['title'] ?? '')), 0, 191),
        'value_money' => number_format($this->helper->parseNumber($item['amount'] ?? 0), 2, '.', ''),
        'value_money_extra' => number_format($this->helper->parseNumber($item['amount2'] ?? 0), 2, '.', ''),
        'value_units' => '0.0000',
        'payload' => json_encode(['is_manual' => 0], JSON_UNESCAPED_UNICODE),
        'updated_at' => time(),
      ];
    }

    // Удаляем только автоматические импортные строки данного источника за месяц.
    $this->database->delete('puls_kpi_metric')
      ->condition('metric_code', array_values(self::DEBT_KIND_METRIC), 'IN')
      ->condition('company_id', $companyId)
      ->condition('source_system', $source)
      ->condition('record_type', 'fact')
      ->condition('period_date', $bounds['start'], '>=')
      ->condition('period_date', $bounds['next'], '<')
      ->execute();

    $this->insertBatch('puls_kpi_metric', array_keys($rows[0]), $rows);
    return count($rows);
  }

  /**
   * Импорт кратких остатков (scrum_remains_brief_*.json -> puls_kpi_metric).
   *
   * @param array<string, mixed> $payload
   */
  public function importRemainsBrief(array $payload): int {
    $company = $this->helper->resolveCompanyByInn((string) ($payload['company_inn'] ?? ''));
    $bounds = $this->helper->resolveMonthBounds($payload['month'] ?? '');
    $items = $payload['load'] ?? [];
    if (!$company || !$bounds || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверный формат файла кратких остатков.');
    }

    $companyId = (int) $company->id;
    $rows = [];
    foreach ($items as $item) {
      $rows[] = [
        'metric_code' => 'inventory.remains_brief',
        'company_id' => $companyId,
        'source_system' => 'erp',
        'record_type' => 'fact',
        'period_date' => $bounds['start'],
        'dimension_type' => 'remains_category',
        'dimension_id' => 0,
        'sub_key' => mb_substr(trim((string) ($item['category'] ?? '')), 0, 191),
        'value_money' => number_format($this->helper->parseNumber($item['amount'] ?? 0), 2, '.', ''),
        'value_money_extra' => '0.00',
        'value_units' => '0.0000',
        'payload' => NULL,
        'updated_at' => time(),
      ];
    }

    $this->database->delete('puls_kpi_metric')
      ->condition('metric_code', 'inventory.remains_brief')
      ->condition('company_id', $companyId)
      ->condition('period_date', $bounds['start'], '>=')
      ->condition('period_date', $bounds['next'], '<')
      ->execute();

    $this->insertBatch('puls_kpi_metric', array_keys($rows[0]), $rows);
    return count($rows);
  }

  /**
   * Импорт производства по заказчикам (scrum_production_clients_*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importProductionClients(array $payload): int {
    $bounds = $this->helper->resolveMonthBounds($payload['month'] ?? '');
    $recordType = $this->helper->resolveRecordType($payload['type'] ?? '', '');
    $ah = $this->helper->resolveCompanyByInn(ImportDataHelper::INN_AH);
    $items = $payload['load'] ?? [];
    if (!$bounds || $recordType === '' || !$ah || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверный формат файла производства по клиентам.');
    }

    $ahId = (int) $ah->id;
    $rows = [];
    foreach ($items as $item) {
      $date = $this->helper->parseDate($item['date'] ?? '') ?? $bounds['start'];
      $clientId = !empty($item['client_id'])
        ? $this->helper->resolveOrCreateClientId($ahId, (string) $item['client_id'])
        : 0;

      $rows[] = [
        'domain' => 'prod_client',
        'company_id' => $ahId,
        'source_system' => 'erp',
        'record_type' => $recordType,
        'record_date' => $date,
        'client_id' => $clientId,
        'nom_id' => 0,
        'direction_id' => 0,
        'quantity' => number_format($this->helper->parseNumber($item['volume'] ?? 0), 4, '.', ''),
        'amount' => '0.00',
        'net_cost' => '0.00',
        'is_toller' => 0,
        'is_manual' => 0,
      ];
    }

    $this->database->delete('puls_trade_production')
      ->condition('domain', 'prod_client')
      ->condition('company_id', $ahId)
      ->condition('record_type', $recordType)
      ->condition('is_manual', 0)
      ->condition('record_date', $bounds['start'], '>=')
      ->condition('record_date', $bounds['next'], '<')
      ->execute();

    $this->insertBatch('puls_trade_production', array_keys($rows[0]), $rows);
    return count($rows);
  }

  /**
   * Импорт объёмов производства по компаниям (scrum_production_volume_*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importProductionVolume(array $payload): int {
    $company = $this->helper->resolveCompanyByInn((string) ($payload['inn'] ?? ''));
    $bounds = $this->helper->resolveMonthBounds($payload['month'] ?? '');
    $recordType = $this->helper->resolveRecordType($payload['type'] ?? '', '');
    $items = $payload['load'] ?? [];
    if (!$company || !$bounds || $recordType === '' || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверный формат файла объёмов производства.');
    }

    $companyId = (int) $company->id;
    $rows = [];
    foreach ($items as $item) {
      $date = $this->helper->parseDate($item['date'] ?? '') ?? $bounds['start'];
      $rows[] = [
        'domain' => 'prod',
        'company_id' => $companyId,
        'source_system' => 'erp',
        'record_type' => $recordType,
        'record_date' => $date,
        'client_id' => 0,
        'nom_id' => 0,
        'direction_id' => 0,
        'quantity' => number_format($this->helper->parseNumber($item['volume'] ?? 0), 4, '.', ''),
        'amount' => '0.00',
        'net_cost' => '0.00',
        'is_toller' => 0,
        'is_manual' => 0,
      ];
    }

    $this->database->delete('puls_trade_production')
      ->condition('domain', 'prod')
      ->condition('company_id', $companyId)
      ->condition('record_type', $recordType)
      ->condition('is_manual', 0)
      ->condition('record_date', $bounds['start'], '>=')
      ->condition('record_date', $bounds['next'], '<')
      ->execute();

    $this->insertBatch('puls_trade_production', array_keys($rows[0]), $rows);
    return count($rows);
  }

  /**
   * Импорт производства по направлениям в шт. (scrum_production_directions_*.json -> puls_kpi_metric).
   *
   * @param array<string, mixed> $payload
   */
  public function importProductionDirections(array $payload): int {
    $company = $this->helper->resolveCompanyByInn((string) ($payload['inn'] ?? ''));
    $bounds = $this->helper->resolveMonthBounds($payload['month'] ?? '');
    $recordType = $this->helper->resolveRecordType($payload['type'] ?? '', '');
    $items = $payload['load'] ?? [];
    if (!$company || !$bounds || !in_array($recordType, ['plan', 'fact'], TRUE) || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверный формат файла производства по направлениям.');
    }

    $companyId = (int) $company->id;
    $now = time();
    $rows = [];
    foreach ($items as $item) {
      $dirName = trim((string) ($item['direction'] ?? ''));
      if ($dirName === '') {
        continue;
      }
      $dirId = $this->helper->resolveOrCreateDirectionByName($dirName, 'erp');
      if ($dirId <= 0) {
        continue;
      }
      $date = !empty($item['date']) ? ($this->helper->parseDate($item['date']) ?? $bounds['start']) : $bounds['start'];
      $volume = $this->helper->parseNumber($item['volume'] ?? 0);

      $rows[] = [
        'metric_code' => 'production.by_directions',
        'company_id' => $companyId,
        'source_system' => 'erp',
        'record_type' => $recordType,
        'period_date' => $date,
        'dimension_type' => 'direction',
        'dimension_id' => $dirId,
        'sub_key' => '',
        'value_money' => '0.00',
        'value_money_extra' => '0.00',
        'value_units' => number_format($volume, 4, '.', ''),
        'payload' => NULL,
        'updated_at' => $now,
      ];
    }

    if ($rows === []) {
      throw new \RuntimeException('В файле производства по направлениям не найдено валидных строк.');
    }

    // Удаляем только импортные записи ERP за месяц, не затрагивая ручной ввод (source_system = 'manual').
    $this->database->delete('puls_kpi_metric')
      ->condition('metric_code', 'production.by_directions')
      ->condition('company_id', $companyId)
      ->condition('source_system', 'erp')
      ->condition('record_type', $recordType)
      ->condition('period_date', $bounds['start'], '>=')
      ->condition('period_date', $bounds['next'], '<')
      ->execute();

    $this->insertBatch('puls_kpi_metric', array_keys($rows[0]), $rows);
    return count($rows);
  }

  /**
   * Импорт отгрузок и контрактов (scrum_ship_*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importShip(array $payload): int {
    $company = $this->helper->resolveCompanyByInn((string) ($payload['company_inn'] ?? ''));
    $recordType = $this->helper->resolveRecordType($payload['type'] ?? '', '');
    $items = $payload['load'] ?? [];
    if (!$company || $recordType === '' || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверный формат файла отгрузок.');
    }

    $companyId = (int) $company->id;
    $sourceRaw = strtolower(trim((string) ($payload['source'] ?? 'erp')));
    $source = $sourceRaw === 'buh' ? 'buh' : 'erp';
    $bounds = !empty($payload['month']) ? $this->helper->resolveMonthBounds($payload['month']) : NULL;
    $fallbackDate = $bounds ? $bounds['start'] : gmdate('Y-m-d');

    $rows = [];
    foreach ($items as $item) {
      $date = !empty($item['date']) ? ($this->helper->parseDate($item['date']) ?? $fallbackDate) : $fallbackDate;
      if ($source === 'erp') {
        $clientId = !empty($item['client_id']) ? $this->helper->resolveOrCreateClientId($companyId, (string) $item['client_id']) : 0;
        $nomId = !empty($item['nom_id']) ? $this->helper->resolveOrCreateNomenclatureId($companyId, (string) $item['nom_id']) : 0;
        $rows[] = [
          'domain' => 'ship',
          'company_id' => $companyId,
          'source_system' => 'erp',
          'record_type' => $recordType,
          'record_date' => $date,
          'client_id' => $clientId,
          'nom_id' => $nomId,
          'direction_id' => 0,
          'quantity' => number_format($this->helper->parseNumber($item['quantity'] ?? 0), 4, '.', ''),
          'amount' => number_format($this->helper->parseNumber($item['amount'] ?? 0), 2, '.', ''),
          'net_cost' => number_format($this->helper->parseNumber($item['net_cost'] ?? 0), 2, '.', ''),
          'is_toller' => 0,
          'is_manual' => 0,
        ];
      }
      else {
        $dirId = !empty($item['direction_id'])
          ? $this->helper->resolveOrCreateDirectionId((string) $item['direction_id'], '', 0, 'buh')
          : 0;
        $rows[] = [
          'domain' => 'ship',
          'company_id' => $companyId,
          'source_system' => 'buh',
          'record_type' => $recordType,
          'record_date' => $date,
          'client_id' => 0,
          'nom_id' => 0,
          'direction_id' => $dirId,
          'quantity' => '0.0000',
          'amount' => number_format($this->helper->parseNumber($item['amount'] ?? 0), 2, '.', ''),
          'net_cost' => '0.00',
          'is_toller' => !empty($item['toller']) ? 1 : 0,
          'is_manual' => 0,
        ];
      }
    }

    $delete = $this->database->delete('puls_trade_production')
      ->condition('domain', 'ship')
      ->condition('company_id', $companyId)
      ->condition('source_system', $source)
      ->condition('record_type', $recordType)
      ->condition('is_manual', 0);
    if ($bounds) {
      $delete->condition('record_date', $bounds['start'], '>=')
        ->condition('record_date', $bounds['next'], '<');
    }
    $delete->execute();

    $this->insertBatch('puls_trade_production', array_keys($rows[0]), $rows);
    return count($rows);
  }

  /**
   * Импорт посуточного плана/выпуска АХ (scrum_plan_*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importProductionPlanAh(array $payload): int {
    $bounds = $this->helper->resolveMonthBounds($payload['month'] ?? '');
    $ah = $this->helper->resolveCompanyByInn(ImportDataHelper::INN_AH);
    $items = $payload['load'] ?? [];
    if (!$bounds || !$ah || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверный формат файла плана производства АХ.');
    }

    $ahId = (int) $ah->id;
    $recordType = !empty($payload['fact']) ? 'fact' : 'plan';
    $rows = [];
    foreach ($items as $item) {
      $date = $this->helper->parseDate($item['date'] ?? '');
      $nomId = !empty($item['artikul_1c'])
        ? $this->helper->resolveOrCreateNomenclatureId($ahId, '', (string) $item['artikul_1c'], '', 'erp', FALSE)
        : 0;
      if (!$date || $nomId <= 0) {
        continue;
      }

      $rows[] = [
        'domain' => 'prod_plan',
        'company_id' => $ahId,
        'source_system' => 'erp',
        'record_type' => $recordType,
        'record_date' => $date,
        'client_id' => 0,
        'nom_id' => $nomId,
        'direction_id' => 0,
        'quantity' => number_format($this->helper->parseNumber($item['output'] ?? 0), 4, '.', ''),
        'amount' => '0.00',
        'net_cost' => '0.00',
        'is_toller' => 0,
        'is_manual' => 0,
      ];
    }

    if ($rows === []) {
      throw new \RuntimeException('Не найдено валидных строк по номенклатуре АХ.');
    }

    $this->database->delete('puls_trade_production')
      ->condition('domain', 'prod_plan')
      ->condition('company_id', $ahId)
      ->condition('record_type', $recordType)
      ->condition('is_manual', 0)
      ->condition('record_date', $bounds['start'], '>=')
      ->condition('record_date', $bounds['next'], '<')
      ->execute();

    $this->insertBatch('puls_trade_production', array_keys($rows[0]), $rows);
    return count($rows);
  }

  /**
   * Импорт плана/факта отгрузки ТД (scrum_td_shipplan_*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importShipPlanTd(array $payload): int {
    $td = $this->helper->resolveCompanyByInn(ImportDataHelper::INN_TD);
    $items = $payload['load'] ?? [];
    $factFlag = isset($payload['fact']) ? (int) $payload['fact'] : 0;
    $recordType = match ($factFlag) {
      1 => 'fact',
      2 => 'deal',
      default => 'plan',
    };
    if (!$td || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверный формат файла отгрузки ТД.');
    }

    $tdId = (int) $td->id;
    $bounds = !empty($payload['month']) ? $this->helper->resolveMonthBounds($payload['month']) : NULL;
    $rows = [];
    foreach ($items as $item) {
      $date = $this->helper->parseDate($item['date'] ?? '') ?? ($bounds['start'] ?? gmdate('Y-m-d'));
      $clientId = !empty($item['clients_id'])
        ? $this->helper->resolveOrCreateClientId($tdId, (string) $item['clients_id'], '', 'erp', FALSE)
        : 0;
      $nomId = !empty($item['artikul_1c'])
        ? $this->helper->resolveOrCreateNomenclatureId($tdId, '', (string) $item['artikul_1c'], '', 'erp', FALSE)
        : 0;
      if ($clientId <= 0 || $nomId <= 0) {
        continue;
      }

      $rows[] = [
        'domain' => 'ship',
        'company_id' => $tdId,
        'source_system' => 'erp',
        'record_type' => $recordType,
        'record_date' => $date,
        'client_id' => $clientId,
        'nom_id' => $nomId,
        'direction_id' => 0,
        'quantity' => number_format($this->helper->parseNumber($item['quantity'] ?? 0), 4, '.', ''),
        'amount' => number_format($this->helper->parseNumber($item['amount'] ?? 0), 2, '.', ''),
        'net_cost' => number_format($this->helper->parseNumber($item['net_amount'] ?? 0), 2, '.', ''),
        'is_toller' => 0,
        'is_manual' => 0,
      ];
    }

    if ($rows === []) {
      throw new \RuntimeException('Не найдено сопоставленных строк отгрузки ТД.');
    }

    $delete = $this->database->delete('puls_trade_production')
      ->condition('domain', 'ship')
      ->condition('company_id', $tdId)
      ->condition('source_system', 'erp')
      ->condition('record_type', $recordType)
      ->condition('is_manual', 0);
    if ($bounds) {
      $delete->condition('record_date', $bounds['start'], '>=')
        ->condition('record_date', $bounds['next'], '<');
    }
    $delete->execute();

    $this->insertBatch('puls_trade_production', array_keys($rows[0]), $rows);
    return count($rows);
  }

  /**
   * Пакетная вставка строк по чанкам.
   *
   * @param array<int, string> $fields
   * @param array<int, array<string, mixed>> $rows
   */
  private function insertBatch(string $table, array $fields, array $rows): void {
    foreach (array_chunk($rows, 1000) as $chunk) {
      $insert = $this->database->insert($table)->fields($fields);
      foreach ($chunk as $row) {
        $insert->values($row);
      }
      $insert->execute();
    }
  }

}
