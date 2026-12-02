<?php

declare(strict_types=1);

namespace Drupal\puls_storage\Repository;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: базовый репозиторий раздельных плоских справочников">
// Назначение: устраняет дублирование логики выборки, поиска по external_id и изоляции по
// (company_id, source_system) для 10 отдельных SQL-таблиц справочников без таксономии Drupal.
//</editor-fold>

/**
 * Базовый универсальный репозиторий плоских таблиц справочников.
 */
abstract class AbstractDictionaryRepository {

  /**
   * Внутризапросный кэш записей [cache_key => row].
   *
   * @var array<string, object|null>
   */
  protected array $lookupCache = [];

  public function __construct(
    protected readonly Connection $database,
  ) {}

  /**
   * Возвращает метаданные поддерживаемых справочников.
   *
   * @return array<string, array<string, mixed>>
   */
  public function getDefinitions(): array {
    return [
      'client' => [
        'table' => 'puls_client',
        'label' => 'Контрагенты',
        'has_company' => TRUE,
        'has_source' => TRUE,
        'has_external_id' => TRUE,
        'has_active' => TRUE,
        'has_parent' => FALSE,
        'extra_fields' => ['inn', 'client_group', 'region_id', 'legacy_tid'],
        'order_by' => ['name' => 'ASC'],
      ],
      'nomenclature' => [
        'table' => 'puls_nomenclature',
        'label' => 'Номенклатура',
        'has_company' => TRUE,
        'has_source' => TRUE,
        'has_external_id' => TRUE,
        'has_active' => TRUE,
        'has_parent' => FALSE,
        'extra_fields' => ['artikul', 'unit', 'nds', 'nom_type', 'client_id', 'is_excluded', 'legacy_tid'],
        'order_by' => ['name' => 'ASC'],
      ],
      'direction' => [
        'table' => 'puls_direction',
        'label' => 'Направления деятельности',
        'has_company' => TRUE,
        'has_source' => TRUE,
        'has_external_id' => TRUE,
        'has_active' => TRUE,
        'has_parent' => FALSE,
        'extra_fields' => ['sort_order', 'legacy_tid'],
        'order_by' => ['sort_order' => 'ASC', 'name' => 'ASC'],
      ],
      'region' => [
        'table' => 'puls_region',
        'label' => 'Регионы',
        'has_company' => FALSE,
        'has_source' => TRUE,
        'has_external_id' => TRUE,
        'has_active' => TRUE,
        'has_parent' => TRUE,
        'extra_fields' => ['legacy_tid'],
        'order_by' => ['name' => 'ASC'],
      ],
      'warehouse' => [
        'table' => 'puls_warehouse',
        'label' => 'Склады',
        'has_company' => TRUE,
        'has_source' => TRUE,
        'has_external_id' => TRUE,
        'has_active' => TRUE,
        'has_parent' => FALSE,
        'extra_fields' => ['legacy_tid'],
        'order_by' => ['name' => 'ASC'],
      ],
      'culture' => [
        'table' => 'puls_culture',
        'label' => 'Культуры',
        'has_company' => FALSE,
        'has_source' => TRUE,
        'has_external_id' => TRUE,
        'has_active' => TRUE,
        'has_parent' => FALSE,
        'extra_fields' => ['legacy_tid'],
        'order_by' => ['name' => 'ASC'],
      ],
      'currency' => [
        'table' => 'puls_currency',
        'label' => 'Валюты',
        'has_company' => FALSE,
        'has_source' => FALSE,
        'has_external_id' => FALSE,
        'has_active' => FALSE,
        'has_parent' => FALSE,
        'extra_fields' => ['iso_code', 'legacy_tid'],
        'order_by' => ['iso_code' => 'ASC'],
      ],
      'outcome_category' => [
        'table' => 'puls_outcome_category',
        'label' => 'Статьи расходов ДС',
        'has_company' => TRUE,
        'has_source' => TRUE,
        'has_external_id' => TRUE,
        'has_active' => TRUE,
        'has_parent' => FALSE,
        'extra_fields' => ['legacy_tid'],
        'order_by' => ['name' => 'ASC'],
      ],
      'bdr_item' => [
        'table' => 'puls_bdr_item',
        'label' => 'Статьи БДР',
        'has_company' => FALSE,
        'has_source' => FALSE,
        'has_external_id' => FALSE,
        'has_active' => TRUE,
        'has_parent' => TRUE,
        'extra_fields' => ['code', 'sort_order', 'legacy_tid'],
        'order_by' => ['sort_order' => 'ASC', 'name' => 'ASC'],
      ],
      'bdds_item' => [
        'table' => 'puls_bdds_item',
        'label' => 'Статьи БДДС',
        'has_company' => FALSE,
        'has_source' => FALSE,
        'has_external_id' => FALSE,
        'has_active' => TRUE,
        'has_parent' => TRUE,
        'extra_fields' => ['code', 'sort_order', 'legacy_tid'],
        'order_by' => ['sort_order' => 'ASC', 'name' => 'ASC'],
      ],
    ];
  }

  /**
   * Возвращает конфигурацию конкретного справочника или бросает исключение.
   */
  public function getDefinition(string $vocab): array {
    $definitions = $this->getDefinitions();
    if (!isset($definitions[$vocab])) {
      throw new \InvalidArgumentException(sprintf('Неизвестный справочник "%s".', $vocab));
    }
    return $definitions[$vocab];
  }

  /**
   * Сбрасывает кэш поиска в памяти.
   */
  public function resetCache(): void {
    $this->lookupCache = [];
  }

  /**
   * Возвращает список записей справочника с фильтрацией и сортировкой.
   *
   * @param array<string, mixed> $filters
   *   Фильтры: company_id, source_system, only_active, status, name_filter,
   *   client_group, nom_type, search, sort, dir, limit, offset.
   *
   * @return array<int, object>
   */
  public function findAll(string $vocab, array $filters = []): array {
    $def = $this->getDefinition($vocab);
    $query = $this->database->select($def['table'], 't')->fields('t');
    $this->applyFilters($query, $vocab, $def, $filters);

    $sort_field = isset($filters['sort']) ? trim((string) $filters['sort']) : '';
    $sort_dir = strtoupper(trim((string) ($filters['dir'] ?? 'ASC'))) === 'DESC' ? 'DESC' : 'ASC';

    $allowed_sorts = ['id', 'name'];
    if ($def['has_company']) {
      $allowed_sorts[] = 'company_id';
    }
    if ($def['has_source']) {
      $allowed_sorts[] = 'source_system';
    }
    if ($def['has_active']) {
      $allowed_sorts[] = 'is_active';
    }
    foreach (['inn', 'artikul', 'nom_type', 'client_group', 'iso_code', 'code', 'sort_order'] as $extra) {
      if (in_array($extra, $def['extra_fields'], TRUE)) {
        $allowed_sorts[] = $extra;
      }
    }

    if ($sort_field !== '' && in_array($sort_field, $allowed_sorts, TRUE)) {
      if ($sort_field === 'name') {
        $query->addExpression("CASE WHEN t.name = '' THEN 1 ELSE 0 END", '_empty_name');
        $query->orderBy('_empty_name', 'ASC');
      }
      $query->orderBy('t.' . $sort_field, $sort_dir);
      if ($sort_field !== 'id') {
        $query->orderBy('t.id', 'ASC');
      }
    }
    else {
      $first_order = TRUE;
      foreach ($def['order_by'] as $field => $direction) {
        if ($first_order && $field === 'name') {
          $query->addExpression("CASE WHEN t.name = '' THEN 1 ELSE 0 END", '_empty_name');
          $query->orderBy('_empty_name', 'ASC');
        }
        $query->orderBy('t.' . $field, $direction);
        $first_order = FALSE;
      }
    }

    if (!empty($filters['limit'])) {
      $query->range((int) ($filters['offset'] ?? 0), (int) $filters['limit']);
    }

    return $query->execute()->fetchAllAssoc('id') ?: [];
  }

  /**
   * Подсчитывает количество записей справочника под фильтрами.
   */
  public function countAll(string $vocab, array $filters = []): int {
    $def = $this->getDefinition($vocab);
    $query = $this->database->select($def['table'], 't');
    $this->applyFilters($query, $vocab, $def, $filters);

    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * Возвращает список уникальных непустых значений дополнительного поля словаря.
   *
   * @return array<int, string>
   */
  public function getDistinctValues(string $vocab, string $field): array {
    $def = $this->getDefinition($vocab);
    if (!in_array($field, $def['extra_fields'], TRUE)) {
      throw new \InvalidArgumentException(sprintf('Поле "%s" не поддерживается справочником "%s".', $field, $vocab));
    }

    $query = $this->database->select($def['table'], 't')
      ->fields('t', [$field])
      ->distinct()
      ->condition('t.' . $field, '', '<>')
      ->orderBy('t.' . $field, 'ASC');

    return array_values($query->execute()->fetchCol());
  }

  /**
   * Собирает сводную статистику записей справочника для KPI-карточек.
   *
   * @return array{
   *   total: int,
   *   active: int,
   *   inactive: int,
   *   empty_name: int,
   *   with_parent: int,
   *   sources: array<string, int>,
   * }
   */
  public function getVocabStats(string $vocab): array {
    $def = $this->getDefinition($vocab);
    $table = $def['table'];

    $total = (int) $this->database->select($table, 't')->countQuery()->execute()->fetchField();
    $empty_name = (int) $this->database->select($table, 't')
      ->condition('t.name', '')
      ->countQuery()
      ->execute()
      ->fetchField();

    $active = $total;
    $inactive = 0;
    if ($def['has_active']) {
      $active = (int) $this->database->select($table, 't')
        ->condition('t.is_active', 1)
        ->countQuery()
        ->execute()
        ->fetchField();
      $inactive = max(0, $total - $active);
    }

    $with_parent = 0;
    if ($def['has_parent']) {
      $with_parent = (int) $this->database->select($table, 't')
        ->condition('t.parent_id', 0, '>')
        ->countQuery()
        ->execute()
        ->fetchField();
    }

    $sources = [];
    if ($def['has_source']) {
      $src_query = $this->database->select($table, 't')
        ->fields('t', ['source_system'])
        ->groupBy('t.source_system');
      $src_query->addExpression('COUNT(*)', 'cnt');
      foreach ($src_query->execute()->fetchAll() as $row) {
        $key = (string) ($row->source_system ?? '');
        if ($key !== '') {
          $sources[$key] = (int) $row->cnt;
        }
      }
    }

    return [
      'total' => $total,
      'active' => $active,
      'inactive' => $inactive,
      'empty_name' => $empty_name,
      'with_parent' => $with_parent,
      'sources' => $sources,
    ];
  }

  /**
   * Применяет общие условия фильтрации к запросу выборки и подсчёта.
   *
   * @param array<string, mixed> $def
   * @param array<string, mixed> $filters
   */
  private function applyFilters(SelectInterface $query, string $vocab, array $def, array $filters): void {
    if ($def['has_company'] && isset($filters['company_id']) && $filters['company_id'] !== '') {
      $query->condition('t.company_id', (int) $filters['company_id']);
    }
    if ($def['has_source'] && !empty($filters['source_system'])) {
      $query->condition('t.source_system', (string) $filters['source_system']);
    }
    if ($def['has_active']) {
      if (!empty($filters['only_active'])) {
        $query->condition('t.is_active', 1);
      }
      elseif (($filters['status'] ?? '') === 'active') {
        $query->condition('t.is_active', 1);
      }
      elseif (($filters['status'] ?? '') === 'inactive') {
        $query->condition('t.is_active', 0);
      }
    }

    $name_filter = (string) ($filters['name_filter'] ?? '');
    if ($name_filter === 'filled') {
      $query->condition('t.name', '', '<>');
    }
    elseif ($name_filter === 'empty') {
      $query->condition('t.name', '');
    }

    if ($vocab === 'client' && !empty($filters['client_group'])) {
      $query->condition('t.client_group', (string) $filters['client_group']);
    }
    if ($vocab === 'nomenclature' && !empty($filters['nom_type'])) {
      $query->condition('t.nom_type', (string) $filters['nom_type']);
    }

    $search = trim((string) ($filters['search'] ?? ''));
    if ($search !== '') {
      $pattern = '%' . $this->database->escapeLike($search) . '%';
      $or = $query->orConditionGroup()->condition('t.name', $pattern, 'LIKE');

      if ($def['has_external_id']) {
        $or->condition('t.external_id', $pattern, 'LIKE');
      }
      if ($vocab === 'nomenclature') {
        $or->condition('t.artikul', $pattern, 'LIKE');
        $or->condition('t.nom_type', $pattern, 'LIKE');
      }
      elseif ($vocab === 'client') {
        $or->condition('t.inn', $pattern, 'LIKE');
        $or->condition('t.client_group', $pattern, 'LIKE');
      }
      elseif ($vocab === 'currency') {
        $or->condition('t.iso_code', $pattern, 'LIKE');
      }
      elseif ($vocab === 'bdr_item' || $vocab === 'bdds_item') {
        $or->condition('t.code', $pattern, 'LIKE');
      }

      if (preg_match('/^#?(\d+)$/', $search, $matches)) {
        $or->condition('t.id', (int) $matches[1]);
      }

      $query->condition($or);
    }
  }

  /**
   * Находит запись справочника по первичному ID.
   */
  public function findById(string $vocab, int $id): ?object {
    if ($id <= 0) {
      return NULL;
    }
    $cache_key = "$vocab:id:$id";
    if (!array_key_exists($cache_key, $this->lookupCache)) {
      $def = $this->getDefinition($vocab);
      $row = $this->database->select($def['table'], 't')
        ->fields('t')
        ->condition('t.id', $id)
        ->execute()
        ->fetchObject();
      $this->lookupCache[$cache_key] = $row ?: NULL;
    }
    return $this->lookupCache[$cache_key];
  }

  /**
   * Находит запись справочника по внешнему GUID/ID 1С с учётом компании и базы-источника.
   */
  public function findByExternalId(string $vocab, int $company_id, string $source_system, string $external_id): ?object {
    $clean_ext = trim($external_id);
    if ($clean_ext === '') {
      return NULL;
    }
    $def = $this->getDefinition($vocab);
    if (!$def['has_external_id']) {
      return NULL;
    }

    $cid = $def['has_company'] ? $company_id : 0;
    $cache_key = "$vocab:ext:$cid:$source_system:$clean_ext";
    if (!array_key_exists($cache_key, $this->lookupCache)) {
      $query = $this->database->select($def['table'], 't')->fields('t');
      if ($def['has_company']) {
        $query->condition('t.company_id', $cid);
      }
      if ($def['has_source']) {
        $query->condition('t.source_system', $source_system);
      }
      $query->condition('t.external_id', $clean_ext);
      $row = $query->range(0, 1)->execute()->fetchObject();
      $this->lookupCache[$cache_key] = $row ?: NULL;
    }

    return $this->lookupCache[$cache_key];
  }

  /**
   * Находит запись справочника по legacy_tid (для миграции из D7 и обратной совместимости).
   */
  public function findByLegacyTid(string $vocab, int $legacy_tid): ?object {
    if ($legacy_tid <= 0) {
      return NULL;
    }
    $cache_key = "$vocab:legacy:$legacy_tid";
    if (!array_key_exists($cache_key, $this->lookupCache)) {
      $def = $this->getDefinition($vocab);
      $row = $this->database->select($def['table'], 't')
        ->fields('t')
        ->condition('t.legacy_tid', $legacy_tid)
        ->range(0, 1)
        ->execute()
        ->fetchObject();
      $this->lookupCache[$cache_key] = $row ?: NULL;
    }
    return $this->lookupCache[$cache_key];
  }

}
