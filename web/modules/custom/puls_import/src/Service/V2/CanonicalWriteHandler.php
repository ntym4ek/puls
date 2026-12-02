<?php

declare(strict_types=1);

namespace Drupal\puls_import\Service\V2;

use Drupal\Core\Database\Connection;
use Drupal\puls_import\Service\DictionaryImportHandler;
use Drupal\puls_import\Service\ImportDataHelper;

//<editor-fold defaultstate="collapsed" desc="Описание: обработчик записи 16 канонических потоков API v2 в БД">
// Назначение: записывает валидированные строки конверта v2 в плоские таблицы puls_* с поддержкой
// режимов full_replace, period_replace и delta, защитой ручного ввода (is_manual = 0 / source_system != manual),
// пакетной вставкой по 1000 строк и расчётом агрегатов до/после для Data Diff и Anomaly Check.
//</editor-fold>

/**
 * Обработчик записи 16 канонических потоков API v2.
 */
final class CanonicalWriteHandler {

  public function __construct(
    private readonly Connection $database,
    private readonly ImportDataHelper $helper,
    private readonly DictionaryImportHandler $dictionaryHandler,
    private readonly CanonicalStreamRegistry $registry,
  ) {}

  /**
   * Снимает текущие агрегаты (число строк и сумму) в данном scope до записи (для Data Diff и Anomaly Check).
   *
   * @param array<string, mixed> $envelope
   *
   * @return array{rows: int, sum: float}
   */
  public function measureScopeSnapshot(string $streamId, array $envelope, ?object $company): array {
    $source = $envelope['source'] ?? [];
    $scope = $envelope['scope'] ?? [];
    $companyId = $company ? (int) $company->id : 0;
    $sourceSys = strtolower(trim((string) ($source['system'] ?? 'erp')));
    $recordType = $this->helper->resolveRecordType($scope['record_type'] ?? 'fact');
    [$dateFrom, $dateTo] = $this->resolvePeriodRange($scope);

    return match ($streamId) {
      'shipments' => $this->aggregateTable(
        'puls_trade_production',
        'amount',
        [
          ['domain', 'ship', '='],
          ['company_id', $companyId, '='],
          ['source_system', $sourceSys, '='],
          ['record_type', $recordType, '='],
          ['is_manual', 0, '='],
        ],
        'record_date',
        $dateFrom,
        $dateTo
      ),
      'cash_flow' => $this->aggregateTable(
        'puls_cash_flow',
        'amount',
        [
          ['flow_dir', strtolower((string) ($scope['flow_dir'] ?? 'in')), '='],
          ['company_id', $companyId, '='],
          ['record_type', $recordType, '='],
          ['is_manual', 0, '='],
        ],
        'record_date',
        $dateFrom,
        $dateTo
      ),
      'production' => $this->measureProductionSnapshot($companyId, $sourceSys, $recordType, (string) ($scope['granularity'] ?? 'company'), $dateFrom, $dateTo),
      'kpi_metrics' => $this->measureKpiSnapshot($envelope, $companyId, $sourceSys, $recordType, $dateFrom, $dateTo),
      'debt_realization' => $this->aggregateTable(
        'puls_debt_realization',
        'debt_amount',
        [['company_id', $companyId, '=']]
      ),
      'remains' => $this->aggregateTable(
        'puls_remains',
        'quantity',
        [['company_id', $companyId, '=']]
      ),
      'bank_docs' => $this->measureBankSnapshot($envelope, $company),
      default => ['rows' => 0, 'sum' => 0.0],
    };
  }

  /**
   * Выполняет запись валидных строк конверта v2 в БД и возвращает количество обработанных строк.
   *
   * @param array<string, mixed> $envelope
   * @param array<int, array<string, mixed>> $validRows
   */
  public function write(string $streamId, array $envelope, array $validRows, ?object $company): int {
    return match ($streamId) {
      'clients', 'nomenclature', 'directions', 'regions', 'warehouses', 'cultures', 'outcome_categories' =>
        $this->writeDictionary($streamId, $envelope, $validRows, $company),
      'shipments' => $this->writeShipments($envelope, $validRows, $company),
      'cash_flow' => $this->writeCashFlow($envelope, $validRows, $company),
      'production' => $this->writeProduction($envelope, $validRows, $company),
      'kpi_metrics' => $this->writeKpiMetrics($envelope, $validRows, $company),
      'bank_docs' => $this->writeBankDocs($envelope, $validRows, $company),
      'debt_realization' => $this->writeDebtRealization($validRows, $company),
      'remains' => $this->writeRemains($envelope, $validRows, $company),
      'analog_prices' => $this->writeAnalogPrices($envelope, $validRows, $company),
      'registrations' => $this->writeRegistrations($envelope, $validRows, $company),
      default => throw new \RuntimeException('Неизвестный канонический поток v2: ' . $streamId),
    };
  }

  /**
   * Записывает один из 7 справочников (поддержка full_replace и delta).
   *
   * @param array<string, mixed> $envelope
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeDictionary(string $streamId, array $envelope, array $validRows, ?object $company): int {
    $source = $envelope['source'] ?? [];
    $scope = $envelope['scope'] ?? [];
    $mode = (string) ($scope['mode'] ?? 'full_replace');
    $sourceSys = strtolower(trim((string) ($source['system'] ?? 'erp')));
    $companyId = $company ? (int) $company->id : 0;
    $isFull = ($mode === 'full_replace');
    $deactivateIds = is_array($envelope['deactivate_ids'] ?? NULL) ? $envelope['deactivate_ids'] : [];

    // Для существующих таблиц справочников переиспользуем логику v1 + delta-деактивацию.
    $count = match ($streamId) {
      'clients' => $this->writeClients($validRows, $companyId, $sourceSys, $isFull),
      'nomenclature' => $this->writeNomenclature($validRows, $companyId, $sourceSys, $isFull),
      'directions' => $this->dictionaryHandler->importDirections([
        'source' => $sourceSys,
        'reload' => $isFull,
        'load' => $validRows,
      ]),
      'regions' => $this->dictionaryHandler->importRegions([
        'reload' => $isFull,
        'load' => $validRows,
      ]),
      'warehouses' => $this->writeWarehouses($validRows, $companyId, $sourceSys, $isFull),
      'cultures' => $this->dictionaryHandler->importCultures([
        'reload' => $isFull,
        'load' => $validRows,
      ]),
      'outcome_categories' => $this->dictionaryHandler->importOutcomeCategories([
        'reload' => $isFull,
        'load' => $validRows,
      ]),
      default => 0,
    };

    if ($mode === 'delta' && $deactivateIds !== []) {
      $tableMap = [
        'clients' => ['puls_client', $companyId, $sourceSys],
        'nomenclature' => ['puls_nomenclature', $companyId, $sourceSys],
        'directions' => ['puls_direction', NULL, $sourceSys],
        'regions' => ['puls_region', NULL, 'erp'],
        'warehouses' => ['puls_warehouse', NULL, 'erp'],
        'cultures' => ['puls_culture', NULL, 'erp'],
        'outcome_categories' => ['puls_outcome_category', NULL, 'buh'],
      ];
      if (isset($tableMap[$streamId])) {
        [$tbl, $compFilter, $srcFilter] = $tableMap[$streamId];
        $this->dictionaryHandler->deactivateByExternalIds($tbl, $deactivateIds, $compFilter, $srcFilter);
      }
    }

    return $count;
  }

  /**
   * Записывает контрагентов с поддержкой source_system и full_replace/delta.
   *
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeClients(array $validRows, int $companyId, string $sourceSys, bool $isFull): int {
    if ($companyId <= 0) {
      throw new \RuntimeException('Не найдена компания для потока clients.');
    }

    $activeIds = [];
    foreach ($validRows as $item) {
      $ext = trim((string) ($item['id'] ?? ''));
      $name = trim((string) ($item['name'] ?? ''));
      if ($ext === '' || $name === '') {
        continue;
      }

      $inn = trim((string) ($item['inn'] ?? ''));
      $regExt = trim((string) ($item['region_id'] ?? ''));
      $regionId = $regExt !== '' ? $this->helper->resolveOrCreateRegionId($regExt) : 0;

      $clientId = $this->helper->resolveOrCreateClientId($companyId, $ext, $name, $sourceSys, TRUE, $inn);
      $fields = [
        'name' => mb_substr($name, 0, 255),
        'client_group' => mb_substr(trim((string) ($item['client_group'] ?? '')), 0, 128),
        'region_id' => $regionId,
        'source_system' => $sourceSys,
        'is_active' => 1,
      ];
      if ($inn !== '') {
        $fields['inn'] = mb_substr($inn, 0, 32);
      }

      $this->database->update('puls_client')
        ->fields($fields)
        ->condition('id', $clientId)
        ->execute();
      $activeIds[] = $clientId;
    }

    if ($isFull && $activeIds !== []) {
      $this->database->update('puls_client')
        ->fields(['is_active' => 0])
        ->condition('company_id', $companyId)
        ->condition('source_system', $sourceSys)
        ->condition('id', $activeIds, 'NOT IN')
        ->execute();
    }

    return count($activeIds);
  }

  /**
   * Записывает номенклатуру с поддержкой source_system и full_replace/delta.
   *
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeNomenclature(array $validRows, int $companyId, string $sourceSys, bool $isFull): int {
    if ($companyId <= 0) {
      throw new \RuntimeException('Не найдена компания для потока nomenclature.');
    }

    $activeIds = [];
    foreach ($validRows as $item) {
      $ext = trim((string) ($item['id'] ?? ''));
      $art = trim((string) ($item['artikul'] ?? ''));
      $name = trim((string) ($item['name'] ?? ''));
      if ($ext === '' || $art === '' || $name === '') {
        continue;
      }

      $clientExt = trim((string) ($item['client_id'] ?? ''));
      $clientId = $clientExt !== '' ? $this->helper->resolveOrCreateClientId($companyId, $clientExt, '', $sourceSys) : 0;
      $nomId = $this->helper->resolveOrCreateNomenclatureId($companyId, $ext, $art, $name, $sourceSys);

      $fields = [
        'external_id' => mb_substr($ext, 0, 64),
        'artikul' => mb_substr($art, 0, 64),
        'name' => mb_substr($name, 0, 255),
        'company_id' => $companyId,
        'source_system' => $sourceSys,
        'is_active' => 1,
      ];
      if (isset($item['unit'])) {
        $fields['unit'] = $this->helper->sanitizeUnit((string) $item['unit']);
      }
      if (isset($item['nds'])) {
        $fields['nds'] = mb_substr(trim((string) $item['nds']), 0, 32);
      }
      if (isset($item['nom_type'])) {
        $fields['nom_type'] = mb_substr(trim((string) $item['nom_type']), 0, 64);
      }
      if ($clientId > 0) {
        $fields['client_id'] = $clientId;
      }

      $this->database->update('puls_nomenclature')
        ->fields($fields)
        ->condition('id', $nomId)
        ->execute();
      $activeIds[] = $nomId;
    }

    if ($isFull && $activeIds !== []) {
      $this->database->update('puls_nomenclature')
        ->fields(['is_active' => 0])
        ->condition('company_id', $companyId)
        ->condition('source_system', $sourceSys)
        ->condition('id', $activeIds, 'NOT IN')
        ->execute();
    }

    return count($activeIds);
  }

  /**
   * Записывает склады с привязкой к company_id (если передан) или ТД по умолчанию.
   *
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeWarehouses(array $validRows, int $companyId, string $sourceSys, bool $isFull): int {
    if ($companyId <= 0) {
      $td = $this->helper->resolveCompanyByCode('td');
      $companyId = $td ? (int) $td->id : 0;
    }

    $activeIds = [];
    foreach ($validRows as $item) {
      $ext = trim((string) ($item['id'] ?? ''));
      $name = trim((string) ($item['name'] ?? ''));
      if ($ext === '' || $name === '') {
        continue;
      }
      $whId = $this->helper->resolveOrCreateWarehouseId($ext, $companyId, $name);
      $this->database->update('puls_warehouse')
        ->fields([
          'name' => mb_substr($name, 0, 255),
          'is_active' => 1,
        ])
        ->condition('id', $whId)
        ->execute();
      $activeIds[] = $whId;
    }

    if ($isFull && $activeIds !== []) {
      $this->database->update('puls_warehouse')
        ->fields(['is_active' => 0])
        ->condition('source_system', $sourceSys)
        ->condition('id', $activeIds, 'NOT IN')
        ->execute();
    }

    return count($activeIds);
  }

  /**
   * Записывает отгрузки, планы и неоплаченные контракты (shipments -> puls_trade_production).
   *
   * @param array<string, mixed> $envelope
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeShipments(array $envelope, array $validRows, ?object $company): int {
    if (!$company) {
      throw new \RuntimeException('Компания не найдена для потока shipments.');
    }

    $companyId = (int) $company->id;
    $sourceSys = strtolower(trim((string) ($envelope['source']['system'] ?? 'erp')));
    $sourceSys = $sourceSys === 'buh' ? 'buh' : 'erp';
    $scope = $envelope['scope'] ?? [];
    $recordType = $this->helper->resolveRecordType($scope['record_type'] ?? 'fact');
    [$dateFrom, $dateTo] = $this->resolvePeriodRange($scope);

    $rows = [];
    foreach ($validRows as $item) {
      $date = $this->helper->parseDate($item['date'] ?? NULL);
      if (!$date) {
        continue;
      }

      if ($sourceSys === 'buh') {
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
          'is_toller' => !empty($item['is_toller']) ? 1 : 0,
          'is_manual' => 0,
        ];
      }
      else {
        $clientId = !empty($item['client_id'])
          ? $this->helper->resolveOrCreateClientId($companyId, (string) $item['client_id'])
          : 0;
        $nomExt = trim((string) ($item['nom_id'] ?? ''));
        $art = trim((string) ($item['artikul'] ?? ''));
        $nomId = ($nomExt !== '' || $art !== '')
          ? $this->helper->resolveOrCreateNomenclatureId($companyId, $nomExt, $art)
          : 0;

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
    }

    $delete = $this->database->delete('puls_trade_production')
      ->condition('domain', 'ship')
      ->condition('company_id', $companyId)
      ->condition('source_system', $sourceSys)
      ->condition('record_type', $recordType)
      ->condition('is_manual', 0);
    if ($dateFrom !== NULL && $dateTo !== NULL) {
      $delete->condition('record_date', $dateFrom, '>=')
        ->condition('record_date', $dateTo, '<=');
    }
    $delete->execute();

    if ($rows !== []) {
      $this->insertBatch('puls_trade_production', array_keys($rows[0]), $rows);
    }

    return count($rows);
  }

  /**
   * Записывает движение денежных средств (cash_flow -> puls_cash_flow).
   *
   * @param array<string, mixed> $envelope
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeCashFlow(array $envelope, array $validRows, ?object $company): int {
    if (!$company) {
      throw new \RuntimeException('Компания не найдена для потока cash_flow.');
    }

    $companyId = (int) $company->id;
    $sourceSys = strtolower(trim((string) ($envelope['source']['system'] ?? 'erp')));
    $scope = $envelope['scope'] ?? [];
    $flowDir = strtolower(trim((string) ($scope['flow_dir'] ?? 'in')));
    $recordType = $this->helper->resolveRecordType($scope['record_type'] ?? 'fact');
    [$dateFrom, $dateTo] = $this->resolvePeriodRange($scope);

    $rows = [];
    foreach ($validRows as $item) {
      $date = $this->helper->parseDate($item['date'] ?? NULL);
      if (!$date) {
        continue;
      }
      $clientId = !empty($item['client_id'])
        ? $this->helper->resolveOrCreateClientId($companyId, (string) $item['client_id'], '', $sourceSys)
        : 0;
      $dirId = !empty($item['direction_id'])
        ? $this->helper->resolveOrCreateDirectionId((string) $item['direction_id'], '', 0, $sourceSys)
        : 0;
      $catId = !empty($item['category_id'])
        ? $this->helper->resolveOrCreateOutcomeCategoryId((string) $item['category_id'], $companyId)
        : 0;

      $rows[] = [
        'flow_dir' => $flowDir,
        'company_id' => $companyId,
        'source_system' => $sourceSys,
        'record_type' => $recordType,
        'record_date' => $date,
        'client_id' => $clientId,
        'direction_id' => $dirId,
        'category_id' => $catId,
        'amount' => number_format($this->helper->parseNumber($item['amount'] ?? 0), 2, '.', ''),
        'is_manual' => 0,
      ];
    }

    $delete = $this->database->delete('puls_cash_flow')
      ->condition('flow_dir', $flowDir)
      ->condition('company_id', $companyId)
      ->condition('record_type', $recordType)
      ->condition('is_manual', 0);
    if ($dateFrom !== NULL && $dateTo !== NULL) {
      $delete->condition('record_date', $dateFrom, '>=')
        ->condition('record_date', $dateTo, '<=');
    }
    $delete->execute();

    if ($rows !== []) {
      $this->insertBatch('puls_cash_flow', array_keys($rows[0]), $rows);
    }

    return count($rows);
  }

  /**
   * Записывает выпуск производства по одному из 4 уровней детализации.
   *
   * @param array<string, mixed> $envelope
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeProduction(array $envelope, array $validRows, ?object $company): int {
    if (!$company) {
      throw new \RuntimeException('Компания не найдена для потока production.');
    }

    $companyId = (int) $company->id;
    $sourceSys = strtolower(trim((string) ($envelope['source']['system'] ?? 'erp')));
    $scope = $envelope['scope'] ?? [];
    $granularity = strtolower(trim((string) ($scope['granularity'] ?? 'company')));
    $recordType = $this->helper->resolveRecordType($scope['record_type'] ?? 'fact');
    [$dateFrom, $dateTo] = $this->resolvePeriodRange($scope);

    if ($granularity === 'direction') {
      $now = time();
      $rows = [];
      foreach ($validRows as $item) {
        $date = $this->helper->parseDate($item['date'] ?? NULL);
        if (!$date) {
          continue;
        }
        $dirId = 0;
        if (!empty($item['direction_id'])) {
          $dirId = $this->helper->resolveOrCreateDirectionId((string) $item['direction_id'], (string) ($item['direction_name'] ?? ''), 0, $sourceSys);
        }
        elseif (!empty($item['direction_name'])) {
          $dirId = $this->helper->resolveOrCreateDirectionByName((string) $item['direction_name'], $sourceSys);
        }
        if ($dirId <= 0) {
          continue;
        }

        $rows[] = [
          'metric_code' => 'production.by_directions',
          'company_id' => $companyId,
          'source_system' => $sourceSys,
          'record_type' => $recordType,
          'period_date' => $date,
          'dimension_type' => 'direction',
          'dimension_id' => $dirId,
          'sub_key' => '',
          'value_money' => '0.00',
          'value_money_extra' => '0.00',
          'value_units' => number_format($this->helper->parseNumber($item['quantity'] ?? 0), 4, '.', ''),
          'payload' => NULL,
          'updated_at' => $now,
        ];
      }

      $delete = $this->database->delete('puls_kpi_metric')
        ->condition('metric_code', 'production.by_directions')
        ->condition('company_id', $companyId)
        ->condition('source_system', $sourceSys)
        ->condition('record_type', $recordType);
      if ($dateFrom !== NULL && $dateTo !== NULL) {
        $delete->condition('period_date', $dateFrom, '>=')
          ->condition('period_date', $dateTo, '<=');
      }
      $delete->execute();

      if ($rows !== []) {
        $this->insertBatch('puls_kpi_metric', array_keys($rows[0]), $rows);
      }
      return count($rows);
    }

    $domain = match ($granularity) {
      'client' => 'prod_client',
      'nomenclature' => 'prod_plan',
      default => 'prod',
    };

    $rows = [];
    foreach ($validRows as $item) {
      $date = $this->helper->parseDate($item['date'] ?? NULL);
      if (!$date) {
        continue;
      }

      $clientId = ($domain === 'prod_client' && !empty($item['client_id']))
        ? $this->helper->resolveOrCreateClientId($companyId, (string) $item['client_id'], '', $sourceSys)
        : 0;
      $nomId = 0;
      if ($domain === 'prod_plan') {
        $nomExt = trim((string) ($item['nom_id'] ?? ''));
        $art = trim((string) ($item['artikul'] ?? ''));
        if ($nomExt !== '' || $art !== '') {
          $nomId = $this->helper->resolveOrCreateNomenclatureId($companyId, $nomExt, $art, '', $sourceSys);
        }
      }

      $rows[] = [
        'domain' => $domain,
        'company_id' => $companyId,
        'source_system' => $sourceSys,
        'record_type' => $recordType,
        'record_date' => $date,
        'client_id' => $clientId,
        'nom_id' => $nomId,
        'direction_id' => 0,
        'quantity' => number_format($this->helper->parseNumber($item['quantity'] ?? 0), 4, '.', ''),
        'amount' => '0.00',
        'net_cost' => '0.00',
        'is_toller' => 0,
        'is_manual' => 0,
      ];
    }

    $delete = $this->database->delete('puls_trade_production')
      ->condition('domain', $domain)
      ->condition('company_id', $companyId)
      ->condition('record_type', $recordType)
      ->condition('is_manual', 0);
    if ($dateFrom !== NULL && $dateTo !== NULL) {
      $delete->condition('record_date', $dateFrom, '>=')
        ->condition('record_date', $dateTo, '<=');
    }
    $delete->execute();

    if ($rows !== []) {
      $this->insertBatch('puls_trade_production', array_keys($rows[0]), $rows);
    }

    return count($rows);
  }

  /**
   * Записывает универсальный поток kpi_metrics (выручка, долги, остатки краткие, БДР/БДДС, HR, инвестиции).
   *
   * @param array<string, mixed> $envelope
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeKpiMetrics(array $envelope, array $validRows, ?object $company): int {
    if (!$company) {
      throw new \RuntimeException('Компания не найдена для потока kpi_metrics.');
    }

    $streamDef = $this->registry->getStream('kpi_metrics');
    $allowedPrefixes = $streamDef['allowed_metric_prefixes'] ?? [];

    $companyId = (int) $company->id;
    $sourceSys = strtolower(trim((string) ($envelope['source']['system'] ?? 'buh')));
    if ($sourceSys === 'manual') {
      throw new \RuntimeException('Для kpi_metrics API v2 запрещено использовать source.system = "manual".');
    }
    $scope = $envelope['scope'] ?? [];
    $recordType = $this->helper->resolveRecordType($scope['record_type'] ?? 'fact');
    $defaultMetric = trim((string) ($scope['metric_code'] ?? ''));
    [$dateFrom, $dateTo] = $this->resolvePeriodRange($scope);
    $now = time();

    $rows = [];
    $metricCodes = [];
    foreach ($validRows as $item) {
      $metricCode = trim((string) ($item['metric_code'] ?? $defaultMetric));
      if ($metricCode === '' || !$this->isMetricAllowed($metricCode, $allowedPrefixes)) {
        throw new \RuntimeException(sprintf('Код метрики "%s" не разрешён белым списком kpi_metrics.', $metricCode));
      }
      $periodDate = $this->helper->parseDate($item['date'] ?? NULL);
      if (!$periodDate) {
        continue;
      }

      $metricCodes[$metricCode] = $metricCode;
      $payloadRaw = $item['payload'] ?? NULL;
      $payloadStr = is_array($payloadRaw)
        ? json_encode($payloadRaw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        : ($payloadRaw !== NULL && $payloadRaw !== '' ? (string) $payloadRaw : NULL);

      $rows[] = [
        'metric_code' => mb_substr($metricCode, 0, 64),
        'company_id' => $companyId,
        'source_system' => $sourceSys,
        'record_type' => $recordType,
        'period_date' => $periodDate,
        'dimension_type' => mb_substr(trim((string) ($item['dimension_type'] ?? '')), 0, 32),
        'dimension_id' => (int) ($item['dimension_id'] ?? 0),
        'sub_key' => mb_substr(trim((string) ($item['sub_key'] ?? '')), 0, 191),
        'value_money' => number_format($this->helper->parseNumber($item['value_money'] ?? 0), 2, '.', ''),
        'value_money_extra' => number_format($this->helper->parseNumber($item['value_money_extra'] ?? 0), 2, '.', ''),
        'value_units' => number_format($this->helper->parseNumber($item['value_units'] ?? 0), 4, '.', ''),
        'payload' => $payloadStr,
        'updated_at' => $now,
      ];
    }

    if ($metricCodes === [] && $defaultMetric !== '') {
      if (!$this->isMetricAllowed($defaultMetric, $allowedPrefixes)) {
        throw new \RuntimeException(sprintf('Код метрики "%s" не разрешён.', $defaultMetric));
      }
      $metricCodes[$defaultMetric] = $defaultMetric;
    }

    if ($metricCodes !== []) {
      $delete = $this->database->delete('puls_kpi_metric')
        ->condition('metric_code', array_values($metricCodes), 'IN')
        ->condition('company_id', $companyId)
        ->condition('source_system', $sourceSys)
        ->condition('record_type', $recordType);
      if ($dateFrom !== NULL && $dateTo !== NULL) {
        $delete->condition('period_date', $dateFrom, '>=')
          ->condition('period_date', $dateTo, '<=');
      }
      $delete->execute();
    }

    if ($rows !== []) {
      $this->insertBatch('puls_kpi_metric', array_keys($rows[0]), $rows);
    }

    return count($rows);
  }

  /**
   * Записывает банковские выписки, кассу и депозиты (bank_docs -> puls_bank_doc).
   *
   * @param array<string, mixed> $envelope
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeBankDocs(array $envelope, array $validRows, ?object $company): int {
    $source = $envelope['source'] ?? [];
    $scope = $envelope['scope'] ?? [];
    $rawCompanyName = trim((string) ($source['company_name'] ?? ''));
    if ($company === NULL && $rawCompanyName !== '') {
      $company = $this->helper->resolveCompanyByName($rawCompanyName);
    }

    $companyId = $company ? (int) $company->id : 0;
    $companyShort = $company ? mb_substr((string) $company->name, 0, 191) : mb_substr($rawCompanyName, 0, 191);
    if ($companyId === 0 && $companyShort === '') {
      throw new \RuntimeException('Не определена организация для потока bank_docs.');
    }

    [$dateFrom, $dateTo] = $this->resolvePeriodRange($scope);
    if ($dateFrom === NULL && !empty($validRows[0]['datetime'])) {
      $dateFrom = $this->helper->parseDate($validRows[0]['datetime']);
      $dateTo = $dateFrom;
    }
    if ($dateFrom === NULL) {
      throw new \RuntimeException('Для bank_docs укажите дату в scope (date_from/date_to) или в строках.');
    }
    $dateTo ??= $dateFrom;
    $baseTs = $this->helper->parseDateTimeTs($dateFrom);

    $rows = [];
    $balances = $envelope['balances'] ?? [];
    if (is_array($balances)) {
      foreach ([1 => 'cash', 2 => 'bank', 3 => 'bankd'] as $docType => $key) {
        if (!isset($balances[$key]) || !is_array($balances[$key])) {
          continue;
        }
        $bal = $balances[$key];
        $startBal = $bal['start'] ?? ($bal[0] ?? 0);
        $endBal = $bal['end'] ?? ($bal[1] ?? 0);
        $rows[] = [
          'company_name' => $companyShort,
          'company_id' => $companyId,
          'doc_type' => $docType,
          'doc_date' => $dateFrom,
          'doc_timestamp' => $baseTs,
          'is_balance' => 1,
          'income' => number_format($this->helper->parseNumber($startBal), 2, '.', ''),
          'outcome' => number_format($this->helper->parseNumber($endBal), 2, '.', ''),
          'agent' => '',
          'purpose' => 'balance',
        ];
      }
    }

    foreach ($validRows as $item) {
      $ts = $this->helper->parseDateTimeTs($item['datetime'] ?? '');
      $dt = $ts > 0 ? gmdate('Y-m-d', $ts) : $dateFrom;
      $purpose = (string) ($item['purpose'] ?? '');
      $isBal = !empty($item['is_balance']) || in_array(trim($purpose), ['balance', 'balance2'], TRUE);

      $rows[] = [
        'company_name' => $companyShort,
        'company_id' => $companyId,
        'doc_type' => (int) ($item['doc_type'] ?? 2),
        'doc_date' => $dt,
        'doc_timestamp' => $ts > 0 ? $ts : $baseTs,
        'is_balance' => $isBal ? 1 : 0,
        'income' => number_format($this->helper->parseNumber($item['income'] ?? 0), 2, '.', ''),
        'outcome' => number_format($this->helper->parseNumber($item['outcome'] ?? 0), 2, '.', ''),
        'agent' => mb_substr(trim((string) ($item['agent'] ?? '')), 0, 255),
        'purpose' => $purpose,
      ];
    }

    if ($companyId > 0) {
      $this->database->delete('puls_bank_doc')
        ->condition('company_id', $companyId)
        ->condition('doc_date', $dateFrom, '>=')
        ->condition('doc_date', $dateTo, '<=')
        ->execute();
      if ($rawCompanyName !== '') {
        $this->database->delete('puls_bank_doc')
          ->condition('company_id', 0)
          ->condition('company_name', mb_substr($rawCompanyName, 0, 191))
          ->condition('doc_date', $dateFrom, '>=')
          ->condition('doc_date', $dateTo, '<=')
          ->execute();
      }
    }
    else {
      $this->database->delete('puls_bank_doc')
        ->condition('company_name', $companyShort)
        ->condition('doc_date', $dateFrom, '>=')
        ->condition('doc_date', $dateTo, '<=')
        ->execute();
    }

    if ($rows !== []) {
      $this->insertBatch('puls_bank_doc', array_keys($rows[0]), $rows);
    }

    return count($rows);
  }

  /**
   * Записывает дебиторскую задолженность по УПД (debt_realization).
   *
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeDebtRealization(array $validRows, ?object $company): int {
    if (!$company) {
      throw new \RuntimeException('Компания не найдена для потока debt_realization.');
    }

    $companyId = (int) $company->id;
    $now = time();
    $rows = [];

    foreach ($validRows as $item) {
      $clientId = !empty($item['client_id'])
        ? $this->helper->resolveOrCreateClientId(
          $companyId,
          (string) $item['client_id'],
          (string) ($item['client_name'] ?? ''),
          'erp',
          TRUE,
          (string) ($item['client_inn'] ?? ''),
        )
        : 0;

      $rows[] = [
        'company_id' => $companyId,
        'client_id' => $clientId,
        'contract_num' => mb_substr(trim((string) ($item['contract_num'] ?? '')), 0, 128),
        'contract_date' => $this->helper->parseDate($item['contract_date'] ?? NULL),
        'order_num' => mb_substr(trim((string) ($item['order_num'] ?? '')), 0, 128),
        'order_date' => $this->helper->parseDate($item['order_date'] ?? NULL),
        'doc_1c_id' => mb_substr(trim((string) ($item['doc_id'] ?? '')), 0, 64),
        'doc_num' => mb_substr(trim((string) ($item['doc_num'] ?? '')), 0, 128),
        'doc_date' => $this->helper->parseDate($item['doc_date'] ?? NULL),
        'due_date' => $this->helper->parseDate($item['due_date'] ?? NULL),
        'doc_amount' => number_format($this->helper->parseNumber($item['doc_amount'] ?? 0), 2, '.', ''),
        'debt_amount' => number_format($this->helper->parseNumber($item['debt_amount'] ?? 0), 2, '.', ''),
        'in_legal' => !empty($item['in_legal']) ? 1 : 0,
        'imported_at' => $now,
      ];
    }

    $this->database->delete('puls_debt_realization')
      ->condition('company_id', $companyId)
      ->execute();

    if ($rows !== []) {
      $this->insertBatch('puls_debt_realization', array_keys($rows[0]), $rows);
    }

    return count($rows);
  }

  /**
   * Записывает складские остатки (remains).
   *
   * @param array<string, mixed> $envelope
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeRemains(array $envelope, array $validRows, ?object $company): int {
    if (!$company) {
      throw new \RuntimeException('Компания не найдена для потока remains.');
    }

    $companyId = (int) $company->id;
    $rows = [];
    foreach ($validRows as $item) {
      $recDate = $this->helper->parseDate($item['date'] ?? NULL);
      $whId = !empty($item['warehouse_id'])
        ? $this->helper->resolveOrCreateWarehouseId((string) $item['warehouse_id'], $companyId)
        : 0;
      $nomExt = trim((string) ($item['nom_id'] ?? ''));
      $art = trim((string) ($item['artikul'] ?? ''));
      $nomId = ($nomExt !== '' || $art !== '')
        ? $this->helper->resolveOrCreateNomenclatureId($companyId, $nomExt, $art)
        : 0;
      if (!$recDate || $whId <= 0 || $nomId <= 0) {
        continue;
      }

      $rows[] = [
        'company_id' => $companyId,
        'record_date' => $recDate,
        'exp_date' => $this->helper->sanitizeExpDate($this->helper->parseDate($item['exp_date'] ?? NULL)),
        'warehouse_id' => $whId,
        'nom_id' => $nomId,
        'quantity' => number_format($this->helper->parseNumber($item['quantity'] ?? 0), 4, '.', ''),
        'price' => number_format($this->helper->parseNumber($item['price'] ?? 0), 2, '.', ''),
      ];
    }

    if ($rows === []) {
      $this->database->delete('puls_remains')
        ->condition('company_id', $companyId)
        ->execute();
      return 0;
    }

    $maxDate = max(array_column($rows, 'record_date'));
    $latestRows = array_values(array_filter(
      $rows,
      static fn(array $row): bool => $row['record_date'] === $maxDate,
    ));

    $this->database->delete('puls_remains')
      ->condition('company_id', $companyId)
      ->execute();

    $this->insertBatch('puls_remains', array_keys($latestRows[0]), $latestRows);
    return count($latestRows);
  }

  /**
   * Записывает цены производителей КНР и курсы валют (analog_prices).
   *
   * @param array<string, mixed> $envelope
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeAnalogPrices(array $envelope, array $validRows, ?object $company): int {
    $companyId = $company ? (int) $company->id : 0;
    $processed = 0;

    foreach ($envelope['currencies'] ?? [] as $currGroup) {
      if (!is_array($currGroup)) {
        continue;
      }
      $rateDate = $this->helper->parseDate($currGroup['date'] ?? '');
      if (!$rateDate) {
        continue;
      }
      foreach ($currGroup['load'] ?? ($currGroup['rates'] ?? []) as $currItem) {
        if (!is_array($currItem)) {
          continue;
        }
        $currId = $this->helper->resolveOrCreateCurrencyId(
          (string) ($currItem['code'] ?? ''),
          (string) ($currItem['name'] ?? '')
        );
        if ($currId <= 0) {
          continue;
        }
        $rate = number_format($this->helper->parseNumber($currItem['rate'] ?? 0), 6, '.', '');
        $this->database->merge('puls_currency_rate')
          ->keys(['rate_date' => $rateDate, 'currency_id' => $currId])
          ->fields(['rate' => $rate])
          ->execute();
        $processed++;
      }
    }

    foreach ($envelope['delete_doc_ids'] ?? [] as $delDocId) {
      $docId = trim((string) $delDocId);
      if ($docId !== '') {
        $this->database->delete('puls_analog_price')
          ->condition('doc_1c_id', mb_substr($docId, 0, 64))
          ->execute();
      }
    }

    $byDoc = [];
    foreach ($validRows as $item) {
      $docId = trim((string) ($item['doc_id'] ?? ''));
      $nomKey = trim((string) ($item['nom_id'] ?? ($item['artikul'] ?? '')));
      if ($docId === '' || $nomKey === '') {
        continue;
      }
      $byDoc[$docId][$nomKey] = $item;
    }

    foreach ($byDoc as $docId => $docItems) {
      $shortDocId = mb_substr($docId, 0, 64);
      $this->database->delete('puls_analog_price')
        ->condition('doc_1c_id', $shortDocId)
        ->execute();

      $rows = [];
      foreach ($docItems as $item) {
        $nomExt = trim((string) ($item['nom_id'] ?? ''));
        $art = trim((string) ($item['artikul'] ?? ''));
        $nomId = $companyId > 0
          ? $this->helper->resolveOrCreateNomenclatureId($companyId, $nomExt, $art)
          : 0;
        $recDate = $this->helper->parseDate($item['date'] ?? NULL);
        if ($nomId <= 0 || !$recDate) {
          continue;
        }

        $rows[] = [
          'doc_1c_id' => $shortDocId,
          'record_date' => $recDate,
          'nom_id' => $nomId,
          'manufacturer' => mb_substr(trim((string) ($item['manufacturer'] ?? '')), 0, 255),
          'price' => number_format($this->helper->parseNumber($item['price'] ?? 0), 4, '.', ''),
          'delivery_china' => number_format($this->helper->parseNumber($item['delivery_china'] ?? 0), 4, '.', ''),
          'customs_tax' => number_format($this->helper->parseNumber($item['customs_tax'] ?? 0), 4, '.', ''),
          'delivery_russia' => number_format($this->helper->parseNumber($item['delivery_russia'] ?? 0), 4, '.', ''),
        ];
      }

      if ($rows !== []) {
        $this->insertBatch('puls_analog_price', array_keys($rows[0]), $rows);
        $processed += count($rows);
      }
    }

    return $processed;
  }

  /**
   * Записывает реестр регистраций СЗР (registrations).
   *
   * @param array<string, mixed> $envelope
   * @param array<int, array<string, mixed>> $validRows
   */
  private function writeRegistrations(array $envelope, array $validRows, ?object $company): int {
    if (!$company) {
      throw new \RuntimeException('Компания не найдена для потока registrations.');
    }

    $companyId = (int) $company->id;
    $processed = 0;
    $pendingBaseLinks = [];
    $activeRegIds = [];

    foreach ($validRows as $item) {
      $extId = trim((string) ($item['id'] ?? ''));
      if ($extId === '') {
        continue;
      }

      $nomIds = [];
      foreach ($item['artikuls'] ?? [] as $art) {
        $artClean = trim((string) $art);
        if ($artClean === '') {
          continue;
        }
        $nomId = $this->helper->resolveOrCreateNomenclatureId($companyId, '', $artClean);
        if ($nomId > 0) {
          $nomIds[] = $nomId;
        }
      }
      if ($nomIds === []) {
        continue;
      }

      $cultureIds = [];
      foreach ($item['culture_ids'] ?? [] as $cultExt) {
        $cultClean = trim((string) $cultExt);
        if ($cultClean === '') {
          continue;
        }
        $cultId = $this->helper->resolveOrCreateCultureId($cultClean);
        if ($cultId > 0) {
          $cultureIds[] = $cultId;
        }
      }

      $regTypeRaw = strtolower(trim((string) ($item['reg_type'] ?? 'base')));
      $regType = in_array($regTypeRaw, ['base', 'ext', 'add'], TRUE) ? $regTypeRaw : 'base';

      $existingId = $this->database->select('puls_registration', 'r')
        ->fields('r', ['id'])
        ->condition('external_id', $extId)
        ->range(0, 1)
        ->execute()
        ->fetchField();

      $record = [
        'external_id' => mb_substr($extId, 0, 64),
        'base_reg_id' => 0,
        'reg_type' => $regType,
        'cert_number' => mb_substr(trim((string) ($item['cert_num'] ?? '')), 0, 128),
        'reg_number' => mb_substr(trim((string) ($item['reg_num'] ?? '')), 0, 128),
        'date_from' => $this->helper->parseDate($item['date_from'] ?? NULL),
        'date_to' => $this->helper->parseDate($item['date_to'] ?? NULL),
        'status' => !empty($item['is_active']) ? 1 : 0,
      ];

      if ($existingId) {
        $regId = (int) $existingId;
        $this->database->update('puls_registration')
          ->fields($record)
          ->condition('id', $regId)
          ->execute();
      }
      else {
        $record['legacy_id'] = 0;
        $regId = (int) $this->database->insert('puls_registration')
          ->fields($record)
          ->execute();
      }

      $activeRegIds[] = $regId;
      $baseExt = trim((string) ($item['base_id'] ?? ''));
      if ($baseExt !== '') {
        $pendingBaseLinks[$regId] = $baseExt;
      }

      $this->database->delete('puls_registration_nom')->condition('reg_id', $regId)->execute();
      foreach (array_unique($nomIds) as $nid) {
        $this->database->insert('puls_registration_nom')
          ->fields(['reg_id' => $regId, 'nom_id' => $nid])
          ->execute();
      }

      $this->database->delete('puls_registration_culture')->condition('reg_id', $regId)->execute();
      foreach (array_unique($cultureIds) as $cid) {
        $this->database->insert('puls_registration_culture')
          ->fields(['reg_id' => $regId, 'culture_id' => $cid])
          ->execute();
      }

      $processed++;
    }

    if ($pendingBaseLinks !== []) {
      $extToId = $this->database->select('puls_registration', 'r')
        ->fields('r', ['external_id', 'id'])
        ->condition('external_id', array_values(array_unique($pendingBaseLinks)), 'IN')
        ->execute()
        ->fetchAllKeyed();

      foreach ($pendingBaseLinks as $regId => $baseExt) {
        if (isset($extToId[$baseExt])) {
          $this->database->update('puls_registration')
            ->fields(['base_reg_id' => (int) $extToId[$baseExt]])
            ->condition('id', $regId)
            ->execute();
        }
      }
    }

    if (($envelope['scope']['mode'] ?? '') === 'delta' && !empty($envelope['deactivate_ids'])) {
      $delExts = array_values(array_filter(array_map('strval', $envelope['deactivate_ids'])));
      if ($delExts !== []) {
        $this->database->update('puls_registration')
          ->fields(['status' => 0])
          ->condition('external_id', $delExts, 'IN')
          ->execute();
      }
    }
    elseif (($envelope['scope']['mode'] ?? '') === 'full_replace' && $activeRegIds !== []) {
      $this->database->update('puls_registration')
        ->fields(['status' => 0])
        ->condition('id', $activeRegIds, 'NOT IN')
        ->execute();
    }

    return $processed;
  }

  /**
   * Извлекает диапазон дат (date_from, date_to) из scope (поддержка month YYYY-MM).
   *
   * @param array<string, mixed> $scope
   *
   * @return array{0: string|null, 1: string|null}
   */
  public function resolvePeriodRange(array $scope): array {
    if (!empty($scope['month'])) {
      $bounds = $this->helper->resolveMonthBounds($scope['month']);
      if ($bounds !== NULL) {
        $nextTs = strtotime($bounds['next'] . ' UTC') ?: 0;
        return [$bounds['start'], $nextTs > 0 ? gmdate('Y-m-d', $nextTs - 86400) : $bounds['start']];
      }
    }

    $from = !empty($scope['date_from']) ? $this->helper->parseDate($scope['date_from']) : NULL;
    $to = !empty($scope['date_to']) ? $this->helper->parseDate($scope['date_to']) : $from;
    return [$from, $to];
  }

  /**
   * Агрегирует количество строк и сумму по таблице для расчёта Data Diff.
   *
   * @param array<int, array{0: string, 1: mixed, 2: string}> $conditions
   *
   * @return array{rows: int, sum: float}
   */
  private function aggregateTable(
    string $table,
    string $sumField,
    array $conditions,
    ?string $dateField = NULL,
    ?string $dateFrom = NULL,
    ?string $dateTo = NULL,
  ): array {
    $query = $this->database->select($table, 't');
    $query->addExpression('COUNT(*)', 'cnt');
    $query->addExpression('COALESCE(SUM(t.' . $sumField . '), 0)', 'total');
    foreach ($conditions as [$field, $val, $op]) {
      $query->condition('t.' . $field, $val, $op);
    }
    if ($dateField !== NULL && $dateFrom !== NULL && $dateTo !== NULL) {
      $query->condition('t.' . $dateField, $dateFrom, '>=')
        ->condition('t.' . $dateField, $dateTo, '<=');
    }
    $res = $query->execute()->fetchObject();
    return [
      'rows' => (int) ($res->cnt ?? 0),
      'sum' => round((float) ($res->total ?? 0), 2),
    ];
  }

  /**
   * Возвращает снимок агрегатов для потока production.
   *
   * @return array{rows: int, sum: float}
   */
  private function measureProductionSnapshot(
    int $companyId,
    string $sourceSys,
    string $recordType,
    string $granularity,
    ?string $dateFrom,
    ?string $dateTo,
  ): array {
    if ($granularity === 'direction') {
      return $this->aggregateTable(
        'puls_kpi_metric',
        'value_units',
        [
          ['metric_code', 'production.by_directions', '='],
          ['company_id', $companyId, '='],
          ['source_system', $sourceSys, '='],
          ['record_type', $recordType, '='],
        ],
        'period_date',
        $dateFrom,
        $dateTo
      );
    }

    $domain = match ($granularity) {
      'client' => 'prod_client',
      'nomenclature' => 'prod_plan',
      default => 'prod',
    };

    return $this->aggregateTable(
      'puls_trade_production',
      'quantity',
      [
        ['domain', $domain, '='],
        ['company_id', $companyId, '='],
        ['record_type', $recordType, '='],
        ['is_manual', 0, '='],
      ],
      'record_date',
      $dateFrom,
      $dateTo
    );
  }

  /**
   * Возвращает снимок агрегатов для потока kpi_metrics.
   *
   * @param array<string, mixed> $envelope
   *
   * @return array{rows: int, sum: float}
   */
  private function measureKpiSnapshot(
    array $envelope,
    int $companyId,
    string $sourceSys,
    string $recordType,
    ?string $dateFrom,
    ?string $dateTo,
  ): array {
    $metricCode = trim((string) ($envelope['scope']['metric_code'] ?? ''));
    if ($metricCode === '' && !empty($envelope['rows'][0]['metric_code'])) {
      $metricCode = trim((string) $envelope['rows'][0]['metric_code']);
    }
    if ($metricCode === '') {
      return ['rows' => 0, 'sum' => 0.0];
    }

    return $this->aggregateTable(
      'puls_kpi_metric',
      'value_money',
      [
        ['metric_code', $metricCode, '='],
        ['company_id', $companyId, '='],
        ['source_system', $sourceSys, '='],
        ['record_type', $recordType, '='],
      ],
      'period_date',
      $dateFrom,
      $dateTo
    );
  }

  /**
   * Возвращает снимок агрегатов для потока bank_docs.
   *
   * @param array<string, mixed> $envelope
   *
   * @return array{rows: int, sum: float}
   */
  private function measureBankSnapshot(array $envelope, ?object $company): array {
    $companyId = $company ? (int) $company->id : 0;
    [$dateFrom, $dateTo] = $this->resolvePeriodRange($envelope['scope'] ?? []);
    if ($companyId <= 0 || $dateFrom === NULL) {
      return ['rows' => 0, 'sum' => 0.0];
    }
    return $this->aggregateTable(
      'puls_bank_doc',
      'income',
      [['company_id', $companyId, '=']],
      'doc_date',
      $dateFrom,
      $dateTo ?? $dateFrom
    );
  }

  /**
   * Проверяет, соответствует ли код метрики белому списку префиксов.
   *
   * @param array<int, string> $prefixes
   */
  private function isMetricAllowed(string $metricCode, array $prefixes): bool {
    foreach ($prefixes as $prefix) {
      if (str_starts_with($metricCode, $prefix)) {
        return TRUE;
      }
    }
    return FALSE;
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
