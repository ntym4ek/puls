<?php

declare(strict_types=1);

namespace Drupal\puls_storage\Repository;

//<editor-fold defaultstate="collapsed" desc="Описание: менеджер операций записи и поиска по плоским справочникам">
// Назначение: единая точка создания, обновления и деактивации позиций справочников для
// конвейера импорта 1С, миграции из D7 и форм ручного управления справочниками.
//</editor-fold>

/**
 * Сервис управления плоскими таблицами справочников.
 */
final class DictionaryManager extends AbstractDictionaryRepository {

  /**
   * Ищет номенклатуру по артикулу строго в рамках (company_id, source_system).
   */
  public function findNomenclatureByArtikul(int $company_id, string $source_system, string $artikul): ?object {
    $clean = trim($artikul);
    if ($clean === '') {
      return NULL;
    }
    $cache_key = "nomenclature:art:$company_id:$source_system:$clean";
    if (!array_key_exists($cache_key, $this->lookupCache)) {
      $row = $this->database->select('puls_nomenclature', 'n')
        ->fields('n')
        ->condition('n.company_id', $company_id)
        ->condition('n.source_system', $source_system)
        ->condition('n.artikul', $clean)
        ->range(0, 1)
        ->execute()
        ->fetchObject();
      $this->lookupCache[$cache_key] = $row ?: NULL;
    }
    return $this->lookupCache[$cache_key];
  }

  /**
   * Создаёт или обновляет запись справочника по внешнему идентификатору 1С.
   *
   * @param array<string, mixed> $data
   *   Поля записи справочника.
   *
   * @return int
   *   Первичный ID созданной или обновлённой записи.
   */
  public function upsertExternal(string $vocab, array $data): int {
    $def = $this->getDefinition($vocab);
    $company_id = $def['has_company'] ? (int) ($data['company_id'] ?? 0) : 0;
    $source_system = $def['has_source'] ? (string) ($data['source_system'] ?? 'erp') : '';
    $external_id = trim((string) ($data['external_id'] ?? ''));

    $existing = NULL;
    if ($vocab === 'nomenclature' && !empty($data['artikul'])) {
      $existing = $this->findNomenclatureByArtikul($company_id, $source_system, (string) $data['artikul']);
    }
    if (!$existing && $external_id !== '') {
      $existing = $this->findByExternalId($vocab, $company_id, $source_system, $external_id);
    }

    $fields = $this->filterAllowedFields($def, $data);
    $this->resetCache();

    if ($existing) {
      $this->database->update($def['table'])
        ->fields($fields)
        ->condition('id', (int) $existing->id)
        ->execute();
      return (int) $existing->id;
    }

    return (int) $this->database->insert($def['table'])
      ->fields($fields)
      ->execute();
  }

  /**
   * Сохраняет ручную позицию справочника (БДР, БДДС, ручные направления и т.д.).
   *
   * @param array<string, mixed> $data
   *   Данные записи (если передан id > 0 — обновление, иначе вставка).
   */
  public function saveManual(string $vocab, array $data): int {
    $def = $this->getDefinition($vocab);
    $id = (int) ($data['id'] ?? 0);
    unset($data['id']);

    if ($def['has_source'] && empty($data['source_system'])) {
      $data['source_system'] = 'manual';
    }

    $fields = $this->filterAllowedFields($def, $data);
    $this->resetCache();

    if ($id > 0) {
      $this->database->update($def['table'])
        ->fields($fields)
        ->condition('id', $id)
        ->execute();
      return $id;
    }

    return (int) $this->database->insert($def['table'])
      ->fields($fields)
      ->execute();
  }

  /**
   * Деактивирует записи при полной выгрузке (reload = 1) строго в рамках (company_id, source_system).
   *
   * Ручные записи (source_system = 'manual') и записи других предприятий/баз не затрагиваются.
   *
   * @param array<int, int> $active_ids
   *   Список ID записей, присутствовавших в текущем файле импорта.
   */
  public function deactivateMissingOnReload(string $vocab, int $company_id, string $source_system, array $active_ids): int {
    $def = $this->getDefinition($vocab);
    if (!$def['has_active'] || $source_system === 'manual') {
      return 0;
    }

    $query = $this->database->update($def['table'])
      ->fields(['is_active' => 0]);

    if ($def['has_company']) {
      $query->condition('company_id', $company_id);
    }
    if ($def['has_source']) {
      $query->condition('source_system', $source_system);
    }
    if ($active_ids !== []) {
      $query->condition('id', $active_ids, 'NOT IN');
    }

    $affected = (int) $query->execute();
    $this->resetCache();
    return $affected;
  }

  /**
   * Отбирает только допустимые колонки для таблицы конкретного справочника.
   *
   * @return array<string, mixed>
   */
  private function filterAllowedFields(array $def, array $data): array {
    $allowed = ['name'];
    if ($def['has_company']) {
      $allowed[] = 'company_id';
    }
    if ($def['has_source']) {
      $allowed[] = 'source_system';
    }
    if ($def['has_external_id']) {
      $allowed[] = 'external_id';
    }
    if ($def['has_active']) {
      $allowed[] = 'is_active';
    }
    if ($def['has_parent']) {
      $allowed[] = 'parent_id';
    }
    $allowed = array_merge($allowed, $def['extra_fields']);

    $result = [];
    foreach ($allowed as $key) {
      if (array_key_exists($key, $data)) {
        $result[$key] = $data[$key];
      }
    }
    return $result;
  }

}
