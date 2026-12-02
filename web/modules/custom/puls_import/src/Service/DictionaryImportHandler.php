<?php

declare(strict_types=1);

namespace Drupal\puls_import\Service;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: обработчик импорта справочников 1С (первая очередь)">
// Назначение: обновляет плоские таблицы справочников (puls_client, puls_direction, puls_nomenclature,
// puls_outcome_category, puls_warehouse, puls_culture, puls_region) с поддержкой флага reload
// для деактивации отсутствующих записей в рамках компании/справочника.
//</editor-fold>

/**
 * Обработчик потоков справочников первой очереди 1С-импорта.
 */
final class DictionaryImportHandler {

  public function __construct(
    private readonly Connection $database,
    private readonly ImportDataHelper $helper,
  ) {}

  /**
   * Общий импорт контрагентов (scrum_hb_clients*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importClients(array $payload): int {
    $items = $payload['load'] ?? [];
    $company = $this->helper->resolveCompanyByInn((string) ($payload['inn'] ?? ''));
    if (!is_array($items) || $items === [] || !$company) {
      throw new \RuntimeException('Отсутствуют load или не найдена компания по ИНН для импорта контрагентов.');
    }

    $companyId = (int) $company->id;
    $activeIds = [];

    foreach ($items as $item) {
      if (empty($item['id']) || empty($item['name'])) {
        continue;
      }
      $ext = trim((string) $item['id']);
      $inn = trim((string) ($item['inn'] ?? ''));
      $regExt = trim((string) ($item['region_id'] ?? ($payload['region_id'] ?? '')));
      $regionId = $regExt !== '' ? $this->helper->resolveOrCreateRegionId($regExt) : 0;

      $clientId = $this->helper->resolveOrCreateClientId($companyId, $ext, (string) $item['name'], 'erp', TRUE, $inn);
      $fields = [
        'name' => mb_substr(trim((string) $item['name']), 0, 255),
        'client_group' => mb_substr(trim((string) ($item['group'] ?? '')), 0, 128),
        'region_id' => $regionId,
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

    if (!empty($payload['reload'])) {
      $this->deactivateMissing('puls_client', $activeIds, $companyId, 'erp');
    }

    return count($activeIds);
  }

  /**
   * Импорт клиентов Торгового Дома (scrum_td_clients_*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importClientsTd(array $payload): int {
    $payload['inn'] = ImportDataHelper::INN_TD;
    return $this->importClients($payload);
  }

  /**
   * Импорт справочника направлений деятельности (scrum_hb_directions*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importDirections(array $payload): int {
    $items = $payload['load'] ?? [];
    if (!is_array($items) || $items === []) {
      throw new \RuntimeException('Отсутствуют данные load для импорта направлений.');
    }

    $source = strtolower(trim((string) ($payload['source'] ?? 'buh')));
    if (!in_array($source, ['buh', 'erp', 'manual'], TRUE)) {
      $source = 'buh';
    }

    $activeIds = [];
    foreach ($items as $item) {
      if (empty($item['id']) || empty($item['name'])) {
        continue;
      }
      $dirId = $this->helper->resolveOrCreateDirectionId((string) $item['id'], (string) $item['name'], 0, $source);
      $this->database->update('puls_direction')
        ->fields([
          'name' => mb_substr(trim((string) $item['name']), 0, 255),
          'source_system' => $source,
          'is_active' => 1,
        ])
        ->condition('id', $dirId)
        ->execute();
      $activeIds[] = $dirId;
    }

    if (!empty($payload['reload'])) {
      $this->deactivateMissing('puls_direction', $activeIds, NULL, $source);
    }

    return count($activeIds);
  }

  /**
   * Общий импорт номенклатуры (scrum_hb_nomenclature*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importNomenclature(array $payload): int {
    return $this->upsertNomenclature($payload, NULL);
  }

  /**
   * Импорт номенклатуры ТД (scrum_td_nom_*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importNomenclatureTd(array $payload): int {
    return $this->upsertNomenclature($payload, ImportDataHelper::INN_TD);
  }

  /**
   * Импорт номенклатуры Агрохимиката с привязкой к давальцу (scrum_nom*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importNomenclatureAh(array $payload): int {
    return $this->upsertNomenclature($payload, ImportDataHelper::INN_AH, TRUE);
  }

  /**
   * Единая логика upsert для всех форматов номенклатуры.
   *
   * @param array<string, mixed> $payload
   */
  private function upsertNomenclature(array $payload, ?string $forcedInn, bool $requireClient = FALSE): int {
    $items = $payload['load'] ?? [];
    $inn = $forcedInn ?? (string) ($payload['inn'] ?? '');
    $company = $this->helper->resolveCompanyByInn($inn);
    if (!is_array($items) || $items === [] || !$company) {
      throw new \RuntimeException('Неверные параметры или не найдена компания для импорта номенклатуры.');
    }

    $companyId = (int) $company->id;
    $activeIds = [];

    foreach ($items as $item) {
      $ext = trim((string) ($item['id'] ?? ''));
      $art = trim((string) ($item['art'] ?? ''));
      $name = trim((string) ($item['name'] ?? ''));
      if ($ext === '' || $name === '' || $art === '') {
        continue;
      }

      $clientExt = trim((string) ($item['client_id'] ?? ($item['dav_id'] ?? '')));
      $clientId = $clientExt !== ''
        ? $this->helper->resolveOrCreateClientId($companyId, $clientExt, '', 'erp', !$requireClient)
        : 0;

      if ($requireClient && $clientId <= 0) {
        throw new \RuntimeException(sprintf('Не найден давалец с ID "%s" при импорте номенклатуры АХ.', $clientExt));
      }

      $nomId = $this->helper->resolveOrCreateNomenclatureId($companyId, $ext, $art, $name);
      $fields = [
        'external_id' => mb_substr($ext, 0, 64),
        'artikul' => mb_substr($art, 0, 64),
        'name' => mb_substr($name, 0, 255),
        'company_id' => $companyId,
        'is_active' => 1,
      ];
      if (isset($item['ei'])) {
        $fields['unit'] = $this->helper->sanitizeUnit((string) $item['ei']);
      }
      if (isset($item['nds'])) {
        $fields['nds'] = mb_substr(trim((string) $item['nds']), 0, 32);
      }
      if (isset($item['vid'])) {
        $fields['nom_type'] = mb_substr(trim((string) $item['vid']), 0, 64);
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

    if (!empty($payload['reload'])) {
      $this->deactivateMissing('puls_nomenclature', $activeIds, $companyId, 'erp');
    }

    return count($activeIds);
  }

  /**
   * Импорт статей расходов ДС (scrum_hb_outcome_categories_*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importOutcomeCategories(array $payload): int {
    $items = $payload['load'] ?? [];
    if (!is_array($items) || $items === []) {
      throw new \RuntimeException('Отсутствуют данные load для импорта статей расходов.');
    }

    $activeIds = [];
    foreach ($items as $item) {
      if (empty($item['id']) || empty($item['name'])) {
        continue;
      }
      $catId = $this->helper->resolveOrCreateOutcomeCategoryId((string) $item['id'], 0, (string) $item['name']);
      $this->database->update('puls_outcome_category')
        ->fields([
          'name' => mb_substr(trim((string) $item['name']), 0, 255),
          'is_active' => 1,
        ])
        ->condition('id', $catId)
        ->execute();
      $activeIds[] = $catId;
    }

    if (!empty($payload['reload'])) {
      $this->deactivateMissing('puls_outcome_category', $activeIds, NULL, 'buh');
    }

    return count($activeIds);
  }

  /**
   * Импорт справочника складов ТД (scrum_td_storage_*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importWarehouses(array $payload): int {
    $items = $payload['load'] ?? [];
    $td = $this->helper->resolveCompanyByCode('td');
    $companyId = $td ? (int) $td->id : 0;
    if (!is_array($items) || $items === []) {
      throw new \RuntimeException('Отсутствуют данные load для импорта складов.');
    }

    $activeIds = [];
    foreach ($items as $item) {
      if (empty($item['id']) || empty($item['name'])) {
        continue;
      }
      $whId = $this->helper->resolveOrCreateWarehouseId((string) $item['id'], $companyId, (string) $item['name']);
      $this->database->update('puls_warehouse')
        ->fields([
          'name' => mb_substr(trim((string) $item['name']), 0, 255),
          'is_active' => 1,
        ])
        ->condition('id', $whId)
        ->execute();
      $activeIds[] = $whId;
    }

    if (!empty($payload['reload'])) {
      $this->deactivateMissing('puls_warehouse', $activeIds, NULL, 'erp');
    }

    return count($activeIds);
  }

  /**
   * Импорт справочника сельскохозяйственных культур (scrum_td_cultures_*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importCultures(array $payload): int {
    $items = $payload['load'] ?? [];
    if (!is_array($items) || $items === []) {
      throw new \RuntimeException('Отсутствуют данные load для импорта культур.');
    }

    $activeIds = [];
    foreach ($items as $item) {
      if (empty($item['id']) || empty($item['name'])) {
        continue;
      }
      $cultureId = $this->helper->resolveOrCreateCultureId((string) $item['id'], (string) $item['name']);
      $this->database->update('puls_culture')
        ->fields([
          'name' => mb_substr(trim((string) $item['name']), 0, 255),
          'is_active' => 1,
        ])
        ->condition('id', $cultureId)
        ->execute();
      $activeIds[] = $cultureId;
    }

    if (!empty($payload['reload'])) {
      $this->deactivateMissing('puls_culture', $activeIds, NULL, 'erp');
    }

    return count($activeIds);
  }

  /**
   * Двухпроходный импорт иерархического справочника регионов (scrum_td_region*.json).
   *
   * @param array<string, mixed> $payload
   */
  public function importRegions(array $payload): int {
    $items = $payload['load'] ?? [];
    if (!is_array($items) || $items === []) {
      throw new \RuntimeException('Отсутствуют данные load для импорта регионов.');
    }

    $idByExt = [];
    foreach ($items as $item) {
      if (empty($item['id']) || empty($item['name'])) {
        continue;
      }
      $ext = trim((string) $item['id']);
      $regId = $this->helper->resolveOrCreateRegionId($ext, (string) $item['name']);
      $this->database->update('puls_region')
        ->fields([
          'name' => mb_substr(trim((string) $item['name']), 0, 255),
          'is_active' => 1,
        ])
        ->condition('id', $regId)
        ->execute();
      $idByExt[$ext] = $regId;
    }

    foreach ($items as $item) {
      $ext = trim((string) ($item['id'] ?? ''));
      $parentExt = trim((string) ($item['parent_id'] ?? ''));
      if ($ext === '' || !isset($idByExt[$ext])) {
        continue;
      }
      $parentId = 0;
      if ($parentExt !== '') {
        $parentId = $idByExt[$parentExt] ?? $this->helper->resolveOrCreateRegionId($parentExt);
      }
      $this->database->update('puls_region')
        ->fields(['parent_id' => $parentId])
        ->condition('id', $idByExt[$ext])
        ->execute();
    }

    if (!empty($payload['reload'])) {
      $this->deactivateMissing('puls_region', array_values($idByExt), NULL, 'erp');
    }

    return count($idByExt);
  }

  /**
   * Деактивирует записи справочника по списку external_id (для delta-обменов v2).
   *
   * @param array<int, string> $externalIds
   */
  public function deactivateByExternalIds(
    string $table,
    array $externalIds,
    ?int $companyId = NULL,
    ?string $sourceSystem = NULL,
  ): int {
    $cleanIds = array_values(array_unique(array_filter(array_map(
      static fn(mixed $id): string => trim((string) $id),
      $externalIds,
    ), static fn(string $v): bool => $v !== '')));

    if ($cleanIds === [] || $sourceSystem === 'manual') {
      return 0;
    }

    $update = $this->database->update($table)
      ->fields(['is_active' => 0])
      ->condition('external_id', $cleanIds, 'IN');

    if ($companyId !== NULL) {
      $update->condition('company_id', $companyId);
    }
    if ($sourceSystem !== NULL) {
      $update->condition('source_system', $sourceSystem);
    }

    return (int) $update->execute();
  }

  /**
   * Отключает отсутствующие в полной выгрузке (reload=true) записи справочника в рамках источника.
   *
   * @param array<int, int> $activeIds
   */
  private function deactivateMissing(
    string $table,
    array $activeIds,
    ?int $companyId = NULL,
    ?string $sourceSystem = NULL,
  ): void {
    if ($sourceSystem === 'manual') {
      return;
    }

    $update = $this->database->update($table)->fields(['is_active' => 0]);
    if ($companyId !== NULL) {
      $update->condition('company_id', $companyId);
    }
    if ($sourceSystem !== NULL) {
      $update->condition('source_system', $sourceSystem);
    }
    if ($activeIds !== []) {
      $update->condition('id', $activeIds, 'NOT IN');
    }
    $update->execute();
  }

}
