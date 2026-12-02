<?php

declare(strict_types=1);

namespace Drupal\puls_migrate_d7\Service;

use Drupal\Core\Database\Connection;
use Drupal\puls_storage\Repository\CompanyRepository;

//<editor-fold defaultstate="collapsed" desc="Описание: мигратор всех 11 плоских справочников Drupal 7 -> Puls">
// Назначение: переносит словари таксономии D7 в отдельные плоские таблицы puls_storage
// с изоляцией по (company_id, source_system), сохранением legacy_tid и иерархий parent_id.
// Сливает устаревшие дубли clients_td и nomenklatura_td с построением единой карты old_tid -> new_id.
//</editor-fold>

/**
 * Сервис миграции справочников из таксономии Drupal 7 в плоские таблицы Puls.
 */
final class DictionaryMigrator {

  /**
   * Идентификаторы исключённой номенклатуры ТД (константа DASH_TD_NOM_ID_LIST_TO_EXCLUDE).
   *
   * @var array<int, int>
   */
  private const EXCLUDED_TD_NOM_TIDS = [
    11743,
    193930,
    194629,
    194367,
    194370,
    194371,
    194366,
    11745,
    11747,
    11746,
  ];

  /**
   * Названия дополнительных валют для дополнения базовых (RUB, CNY, USD).
   *
   * @var array<string, string>
   */
  private const CURRENCY_NAMES_RU = [
    'RUB' => 'Российский рубль',
    'CNY' => 'Китайский юань',
    'USD' => 'Доллар США',
    'EUR' => 'Евро',
    'INR' => 'Индийская рупия',
    'JPY' => 'Японская иена',
    'KZT' => 'Казахстанский тенге',
    'TRY' => 'Турецкая лира',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly CompanyRepository $companyRepository,
  ) {}

  /**
   * Переносит все 11 справочников и возвращает карты сопоставления идентификаторов.
   *
   * @return array<string, mixed>
   *   Ключи: 'counts', 'maps', 'elapsed_sec'.
   */
  public function migrate(Connection $legacy): array {
    $started = microtime(TRUE);

    // Очищаем таблицы справочников (кроме puls_company и puls_currency, где фиксированы базовые ID).
    foreach ([
      'puls_nomenclature',
      'puls_client',
      'puls_direction',
      'puls_bdds_item',
      'puls_bdr_item',
      'puls_outcome_category',
      'puls_culture',
      'puls_warehouse',
      'puls_region',
    ] as $table) {
      $this->database->truncate($table)->execute();
    }

    $vids = $this->loadVocabularyMap($legacy);
    $companyMaps = $this->syncCompanies($legacy, $vids['companies'] ?? 0);
    $currencyMap = $this->syncCurrencies($legacy, $vids['currencies'] ?? 0);
    $regionMap = $this->migrateRegions($legacy, $vids['regions'] ?? 0);
    $tdCompanyId = $companyMaps['by_code']['td'] ?? 0;

    $warehouseMap = $this->migrateWarehouses($legacy, $vids['warehouses'] ?? 0, $tdCompanyId);
    $cultureMap = $this->migrateCultures($legacy, $vids['cultures'] ?? 0);
    $outcomeCatMap = $this->migrateOutcomeCategories($legacy, $vids['outcome_categories'] ?? 0);
    $bdrMap = $this->migrateBudgetItems($legacy, $vids['bdr'] ?? 0, 'puls_bdr_item', 'bdr');
    $bddsMap = $this->migrateBudgetItems($legacy, $vids['bdds'] ?? 0, 'puls_bdds_item', 'bdds');
    $directionMap = $this->migrateDirections($legacy, $vids['directions'] ?? 0);
    $clientData = $this->migrateClients(
      $legacy,
      $vids['clients'] ?? 0,
      $vids['clients_td'] ?? 0,
      $companyMaps['by_tid'],
      $tdCompanyId,
      $regionMap
    );
    $nomData = $this->migrateNomenclature(
      $legacy,
      $vids['nomenklatura'] ?? 0,
      $vids['nomenklatura_td'] ?? 0,
      $companyMaps['by_tid'],
      $tdCompanyId,
      $clientData['map']
    );

    $this->companyRepository->resetCache();

    return [
      'counts' => [
        'puls_company' => count($companyMaps['by_code']),
        'puls_currency' => count($currencyMap),
        'puls_region' => count($regionMap),
        'puls_warehouse' => count($warehouseMap),
        'puls_culture' => count($cultureMap),
        'puls_outcome_category' => count($outcomeCatMap),
        'puls_bdr_item' => count($bdrMap),
        'puls_bdds_item' => count($bddsMap),
        'puls_direction' => count($directionMap),
        'puls_client' => $clientData['inserted'],
        'puls_client_td_merged' => $clientData['merged'],
        'puls_nomenclature' => $nomData['inserted'],
        'puls_nomenclature_td_merged' => $nomData['merged'],
        'puls_nomenclature_excluded' => $nomData['excluded'],
      ],
      'maps' => [
        'company_by_tid' => $companyMaps['by_tid'],
        'company_by_code' => $companyMaps['by_code'],
        'company_by_inn' => $companyMaps['by_inn'],
        'currency' => $currencyMap,
        'region' => $regionMap,
        'warehouse' => $warehouseMap,
        'culture' => $cultureMap,
        'outcome_category' => $outcomeCatMap,
        'bdr' => $bdrMap,
        'bdds' => $bddsMap,
        'direction' => $directionMap,
        'client' => $clientData['map'],
        'nomenclature' => $nomData['map'],
      ],
      'elapsed_sec' => round(microtime(TRUE) - $started, 2),
    ];
  }

  /**
   * Восстанавливает карты сопоставления из уже заполненных таблиц Puls (для частичного прогона).
   *
   * @return array<string, mixed>
   */
  public function buildMapsFromStorage(Connection $legacy): array {
    $vids = $this->loadVocabularyMap($legacy);
    $byCode = [];
    $byTid = [];
    $byInn = [];
    foreach ($this->companyRepository->getAll(FALSE) as $company) {
      $id = (int) $company->id;
      $byCode[$company->code] = $id;
      if ((int) $company->legacy_tid > 0) {
        $byTid[(int) $company->legacy_tid] = $id;
      }
      if (!empty($company->inn)) {
        $byInn[(string) $company->inn] = $id;
      }
    }

    $simpleMap = function (string $table): array {
      $rows = $this->database->select($table, 't')
        ->fields('t', ['id', 'legacy_tid'])
        ->condition('legacy_tid', 0, '>')
        ->execute()
        ->fetchAll();
      $map = [];
      foreach ($rows as $r) {
        $map[(int) $r->legacy_tid] = (int) $r->id;
      }
      return $map;
    };

    $clientMap = $simpleMap('puls_client');
    $clientsTdVid = $vids['clients_td'] ?? 0;
    if ($clientsTdVid > 0) {
      $tdCompanyId = $byCode['td'] ?? 0;
      $extToId = $this->database->select('puls_client', 'c')
        ->fields('c', ['external_id', 'id'])
        ->condition('company_id', $tdCompanyId)
        ->condition('external_id', '', '<>')
        ->execute()
        ->fetchAllKeyed();
      $tdRows = $legacy->query(
        'SELECT t.tid, fcid.field_client_id_value AS ext_id
         FROM {taxonomy_term_data} t
         LEFT JOIN {field_data_field_client_id} fcid ON fcid.entity_id = t.tid AND fcid.entity_type = :et AND fcid.deleted = 0 AND fcid.delta = 0
         WHERE t.vid = :vid',
        [':et' => 'taxonomy_term', ':vid' => $clientsTdVid]
      )->fetchAll();
      foreach ($tdRows as $r) {
        $ext = trim((string) ($r->ext_id ?? ''));
        if ($ext !== '' && isset($extToId[$ext])) {
          $clientMap[(int) $r->tid] = (int) $extToId[$ext];
        }
      }
    }

    $nomMap = $simpleMap('puls_nomenclature');
    $nomTdVid = $vids['nomenklatura_td'] ?? 0;
    if ($nomTdVid > 0) {
      $tdCompanyId = $byCode['td'] ?? 0;
      $extToId = $this->database->select('puls_nomenclature', 'n')
        ->fields('n', ['external_id', 'id'])
        ->condition('company_id', $tdCompanyId)
        ->condition('external_id', '', '<>')
        ->execute()
        ->fetchAllKeyed();
      $artToId = $this->database->select('puls_nomenclature', 'n')
        ->fields('n', ['artikul', 'id'])
        ->condition('company_id', $tdCompanyId)
        ->condition('artikul', '', '<>')
        ->execute()
        ->fetchAllKeyed();
      $tdRows = $legacy->query(
        'SELECT t.tid, fid.field_1c_id_value AS ext_id, fa.field_nom_artikul_value AS art
         FROM {taxonomy_term_data} t
         LEFT JOIN {field_data_field_1c_id} fid ON fid.entity_id = t.tid AND fid.entity_type = :et AND fid.deleted = 0 AND fid.delta = 0
         LEFT JOIN {field_data_field_nom_artikul} fa ON fa.entity_id = t.tid AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0
         WHERE t.vid = :vid',
        [':et' => 'taxonomy_term', ':vid' => $nomTdVid]
      )->fetchAll();
      foreach ($tdRows as $r) {
        $tid = (int) $r->tid;
        if (isset($nomMap[$tid])) {
          continue;
        }
        $ext = trim((string) ($r->ext_id ?? ''));
        $art = trim((string) ($r->art ?? ''));
        if ($ext !== '' && isset($extToId[$ext])) {
          $nomMap[$tid] = (int) $extToId[$ext];
        }
        elseif ($art !== '' && isset($artToId[$art])) {
          $nomMap[$tid] = (int) $artToId[$art];
        }
      }
    }

    return [
      'company_by_tid' => $byTid,
      'company_by_code' => $byCode,
      'company_by_inn' => $byInn,
      'currency' => $simpleMap('puls_currency'),
      'region' => $simpleMap('puls_region'),
      'warehouse' => $simpleMap('puls_warehouse'),
      'culture' => $simpleMap('puls_culture'),
      'outcome_category' => $simpleMap('puls_outcome_category'),
      'bdr' => $simpleMap('puls_bdr_item'),
      'bdds' => $simpleMap('puls_bdds_item'),
      'direction' => $simpleMap('puls_direction'),
      'client' => $clientMap,
      'nomenclature' => $nomMap,
    ];
  }

  /**
   * Загружает соответствие machine_name => vid словарей таксономии D7.
   *
   * @return array<string, int>
   */
  private function loadVocabularyMap(Connection $legacy): array {
    $rows = $legacy->query('SELECT machine_name, vid FROM {taxonomy_vocabulary}')->fetchAll();
    $vids = [];
    foreach ($rows as $row) {
      $vids[(string) $row->machine_name] = (int) $row->vid;
    }
    return $vids;
  }

  /**
   * Синхронизирует legacy_tid в puls_company (не трогая существующие primary id).
   *
   * @return array{by_tid: array<int, int>, by_code: array<string, int>, by_inn: array<string, int>}
   */
  private function syncCompanies(Connection $legacy, int $vid): array {
    if ($vid > 0) {
      $terms = $legacy->query(
        'SELECT t.tid, t.name, f1.field_1c_id_value AS inn
         FROM {taxonomy_term_data} t
         LEFT JOIN {field_data_field_1c_id} f1 ON f1.entity_id = t.tid AND f1.entity_type = :et AND f1.deleted = 0 AND f1.delta = 0
         WHERE t.vid = :vid',
        [':et' => 'taxonomy_term', ':vid' => $vid]
      )->fetchAll();

      foreach ($terms as $term) {
        $inn = trim((string) ($term->inn ?? ''));
        $name = trim((string) $term->name);
        $tid = (int) $term->tid;

        if ($inn !== '') {
          $this->database->update('puls_company')
            ->fields(['legacy_tid' => $tid, 'is_active' => 1])
            ->condition('inn', $inn)
            ->execute();
        }
        elseif (mb_stripos($name, 'Холдинг') !== FALSE) {
          $this->database->update('puls_company')
            ->fields(['legacy_tid' => $tid, 'is_active' => 1])
            ->condition('code', 'gk')
            ->execute();
        }
      }
    }

    $this->companyRepository->resetCache();
    $byTid = [];
    $byCode = [];
    $byInn = [];
    foreach ($this->companyRepository->getAll(FALSE) as $company) {
      $id = (int) $company->id;
      $byCode[$company->code] = $id;
      if ((int) $company->legacy_tid > 0) {
        $byTid[(int) $company->legacy_tid] = $id;
      }
      if (!empty($company->inn)) {
        $byInn[(string) $company->inn] = $id;
      }
    }

    return [
      'by_tid' => $byTid,
      'by_code' => $byCode,
      'by_inn' => $byInn,
    ];
  }

  /**
   * Синхронизирует справочник валют (добавляя недостающие из D7 и сохраняя legacy_tid).
   *
   * @return array<int, int>
   */
  private function syncCurrencies(Connection $legacy, int $vid): array {
    $map = [];
    if ($vid <= 0) {
      return $map;
    }

    $terms = $legacy->query('SELECT tid, name FROM {taxonomy_term_data} WHERE vid = :vid', [':vid' => $vid])->fetchAll();
    foreach ($terms as $term) {
      $iso = strtoupper($this->trunc(trim((string) $term->name), 8));
      $tid = (int) $term->tid;
      if ($iso === '') {
        continue;
      }

      $existingId = $this->database->select('puls_currency', 'c')
        ->fields('c', ['id'])
        ->condition('iso_code', $iso)
        ->execute()
        ->fetchField();

      if ($existingId) {
        $this->database->update('puls_currency')
          ->fields(['legacy_tid' => $tid])
          ->condition('id', (int) $existingId)
          ->execute();
        $map[$tid] = (int) $existingId;
      }
      else {
        $newId = (int) $this->database->insert('puls_currency')
          ->fields([
            'iso_code' => $iso,
            'name' => $this->trunc(self::CURRENCY_NAMES_RU[$iso] ?? $iso, 64),
            'legacy_tid' => $tid,
          ])
          ->execute();
        $map[$tid] = $newId;
      }
    }

    return $map;
  }

  /**
   * Мигрирует иерархический справочник регионов (в 2 прохода).
   *
   * @return array<int, int>
   */
  private function migrateRegions(Connection $legacy, int $vid): array {
    if ($vid <= 0) {
      return [];
    }

    $rows = $legacy->query(
      'SELECT t.tid, t.name, h.parent, f1.field_1c_id_value AS ext_id
       FROM {taxonomy_term_data} t
       LEFT JOIN {taxonomy_term_hierarchy} h ON h.tid = t.tid
       LEFT JOIN {field_data_field_1c_id} f1 ON f1.entity_id = t.tid AND f1.entity_type = :et AND f1.deleted = 0 AND f1.delta = 0
       WHERE t.vid = :vid
       ORDER BY t.tid ASC',
      [':et' => 'taxonomy_term', ':vid' => $vid]
    )->fetchAll();

    $map = [];
    $parents = [];
    foreach ($rows as $row) {
      $tid = (int) $row->tid;
      $newId = (int) $this->database->insert('puls_region')
        ->fields([
          'parent_id' => 0,
          'source_system' => 'erp',
          'external_id' => $this->trunc(trim((string) ($row->ext_id ?? '')), 64),
          'name' => $this->trunc(trim((string) $row->name), 255),
          'legacy_tid' => $tid,
          'is_active' => 1,
        ])
        ->execute();
      $map[$tid] = $newId;
      if ((int) ($row->parent ?? 0) > 0) {
        $parents[$newId] = (int) $row->parent;
      }
    }

    foreach ($parents as $newId => $oldParentTid) {
      if (isset($map[$oldParentTid])) {
        $this->database->update('puls_region')
          ->fields(['parent_id' => $map[$oldParentTid]])
          ->condition('id', $newId)
          ->execute();
      }
    }

    return $map;
  }

  /**
   * Мигрирует склады.
   *
   * @return array<int, int>
   */
  private function migrateWarehouses(Connection $legacy, int $vid, int $tdCompanyId): array {
    if ($vid <= 0) {
      return [];
    }

    $rows = $legacy->query(
      'SELECT t.tid, t.name, f1.field_1c_id_value AS ext_id, COALESCE(fs.field_status_value, 1) AS st
       FROM {taxonomy_term_data} t
       LEFT JOIN {field_data_field_1c_id} f1 ON f1.entity_id = t.tid AND f1.entity_type = :et AND f1.deleted = 0 AND f1.delta = 0
       LEFT JOIN {field_data_field_status} fs ON fs.entity_id = t.tid AND fs.entity_type = :et AND fs.deleted = 0 AND fs.delta = 0
       WHERE t.vid = :vid
       ORDER BY t.tid ASC',
      [':et' => 'taxonomy_term', ':vid' => $vid]
    )->fetchAll();

    $map = [];
    foreach ($rows as $row) {
      $tid = (int) $row->tid;
      $map[$tid] = (int) $this->database->insert('puls_warehouse')
        ->fields([
          'company_id' => $tdCompanyId,
          'source_system' => 'erp',
          'external_id' => $this->trunc(trim((string) ($row->ext_id ?? '')), 64),
          'name' => $this->trunc(trim((string) $row->name), 255),
          'legacy_tid' => $tid,
          'is_active' => (int) $row->st ? 1 : 0,
        ])
        ->execute();
    }

    return $map;
  }

  /**
   * Мигрирует сельхозкультуры.
   *
   * @return array<int, int>
   */
  private function migrateCultures(Connection $legacy, int $vid): array {
    if ($vid <= 0) {
      return [];
    }

    $rows = $legacy->query(
      'SELECT t.tid, t.name, f1.field_1c_id_value AS ext_id, COALESCE(fs.field_status_value, 1) AS st
       FROM {taxonomy_term_data} t
       LEFT JOIN {field_data_field_1c_id} f1 ON f1.entity_id = t.tid AND f1.entity_type = :et AND f1.deleted = 0 AND f1.delta = 0
       LEFT JOIN {field_data_field_status} fs ON fs.entity_id = t.tid AND fs.entity_type = :et AND fs.deleted = 0 AND fs.delta = 0
       WHERE t.vid = :vid
       ORDER BY t.tid ASC',
      [':et' => 'taxonomy_term', ':vid' => $vid]
    )->fetchAll();

    $map = [];
    foreach ($rows as $row) {
      $tid = (int) $row->tid;
      $map[$tid] = (int) $this->database->insert('puls_culture')
        ->fields([
          'source_system' => 'erp',
          'external_id' => $this->trunc(trim((string) ($row->ext_id ?? '')), 64),
          'name' => $this->trunc(trim((string) $row->name), 255),
          'legacy_tid' => $tid,
          'is_active' => (int) $row->st ? 1 : 0,
        ])
        ->execute();
    }

    return $map;
  }

  /**
   * Мигрирует статьи расходов ДС (источник 1С:Бухгалтерия -> source_system='buh').
   *
   * @return array<int, int>
   */
  private function migrateOutcomeCategories(Connection $legacy, int $vid): array {
    if ($vid <= 0) {
      return [];
    }

    $rows = $legacy->query(
      'SELECT t.tid, t.name, f1.field_1c_id_value AS ext_id, COALESCE(fs.field_status_value, 1) AS st
       FROM {taxonomy_term_data} t
       LEFT JOIN {field_data_field_1c_id} f1 ON f1.entity_id = t.tid AND f1.entity_type = :et AND f1.deleted = 0 AND f1.delta = 0
       LEFT JOIN {field_data_field_status} fs ON fs.entity_id = t.tid AND fs.entity_type = :et AND fs.deleted = 0 AND fs.delta = 0
       WHERE t.vid = :vid
       ORDER BY t.tid ASC',
      [':et' => 'taxonomy_term', ':vid' => $vid]
    )->fetchAll();

    $map = [];
    foreach ($rows as $row) {
      $tid = (int) $row->tid;
      $map[$tid] = (int) $this->database->insert('puls_outcome_category')
        ->fields([
          'company_id' => 0,
          'source_system' => 'buh',
          'external_id' => $this->trunc(trim((string) ($row->ext_id ?? '')), 64),
          'name' => $this->trunc(trim((string) $row->name), 255),
          'legacy_tid' => $tid,
          'is_active' => (int) $row->st ? 1 : 0,
        ])
        ->execute();
    }

    return $map;
  }

  /**
   * Мигрирует иерархические статьи бюджетов (БДР и БДДС).
   *
   * @return array<int, int>
   */
  private function migrateBudgetItems(Connection $legacy, int $vid, string $targetTable, string $codePrefix): array {
    if ($vid <= 0) {
      return [];
    }

    $rows = $legacy->query(
      'SELECT t.tid, t.name, t.weight, h.parent
       FROM {taxonomy_term_data} t
       LEFT JOIN {taxonomy_term_hierarchy} h ON h.tid = t.tid
       WHERE t.vid = :vid
       ORDER BY t.weight ASC, t.tid ASC',
      [':vid' => $vid]
    )->fetchAll();

    $map = [];
    $parents = [];
    foreach ($rows as $row) {
      $tid = (int) $row->tid;
      $newId = (int) $this->database->insert($targetTable)
        ->fields([
          'parent_id' => 0,
          'code' => $codePrefix . '_' . $tid,
          'name' => $this->trunc(trim((string) $row->name), 255),
          'sort_order' => (int) $row->weight,
          'legacy_tid' => $tid,
          'is_active' => 1,
        ])
        ->execute();
      $map[$tid] = $newId;
      if ((int) ($row->parent ?? 0) > 0) {
        $parents[$newId] = (int) $row->parent;
      }
    }

    foreach ($parents as $newId => $oldParentTid) {
      if (isset($map[$oldParentTid])) {
        $this->database->update($targetTable)
          ->fields(['parent_id' => $map[$oldParentTid]])
          ->condition('id', $newId)
          ->execute();
      }
    }

    return $map;
  }

  /**
   * Мигрирует единый словарь направлений деятельности (buh, erp, manual) по field_source.
   *
   * @return array<int, int>
   */
  private function migrateDirections(Connection $legacy, int $vid): array {
    if ($vid <= 0) {
      return [];
    }

    $rows = $legacy->query(
      'SELECT t.tid, t.name, t.weight,
              f1.field_1c_id_value AS ext_id,
              fs_src.field_source_value AS src,
              COALESCE(fs.field_status_value, 1) AS st
       FROM {taxonomy_term_data} t
       LEFT JOIN {field_data_field_1c_id} f1 ON f1.entity_id = t.tid AND f1.entity_type = :et AND f1.deleted = 0 AND f1.delta = 0
       LEFT JOIN {field_data_field_source} fs_src ON fs_src.entity_id = t.tid AND fs_src.entity_type = :et AND fs_src.deleted = 0 AND fs_src.delta = 0
       LEFT JOIN {field_data_field_status} fs ON fs.entity_id = t.tid AND fs.entity_type = :et AND fs.deleted = 0 AND fs.delta = 0
       WHERE t.vid = :vid
       ORDER BY t.weight ASC, t.tid ASC',
      [':et' => 'taxonomy_term', ':vid' => $vid]
    )->fetchAll();

    $map = [];
    foreach ($rows as $row) {
      $tid = (int) $row->tid;
      $src = strtolower(trim((string) ($row->src ?? '')));
      if (!in_array($src, ['buh', 'erp', 'manual'], TRUE)) {
        $src = 'buh';
      }

      $map[$tid] = (int) $this->database->insert('puls_direction')
        ->fields([
          'company_id' => 0,
          'source_system' => $src,
          'external_id' => $this->trunc(trim((string) ($row->ext_id ?? '')), 64),
          'name' => $this->trunc(trim((string) $row->name), 255),
          'sort_order' => (int) $row->weight,
          'legacy_tid' => $tid,
          'is_active' => (int) $row->st ? 1 : 0,
        ])
        ->execute();
    }

    return $map;
  }

  /**
   * Мигрирует контрагентов из словарей clients и clients_td в единую puls_client.
   *
   * @param array<int, int> $companyByTid
   * @param array<int, int> $regionMap
   *
   * @return array{inserted: int, merged: int, map: array<int, int>}
   */
  private function migrateClients(
    Connection $legacy,
    int $clientsVid,
    int $clientsTdVid,
    array $companyByTid,
    int $tdCompanyId,
    array $regionMap,
  ): array {
    $map = [];
    $tdIndexByExt = [];
    $inserted = 0;
    $merged = 0;

    if ($clientsVid > 0) {
      $rows = $legacy->query(
        'SELECT t.tid, t.name,
                f1.field_1c_id_value AS ext_id,
                finn.field_inn_value AS inn,
                fg.field_client_group_value AS client_group,
                fc.field_kccc_company_tid AS comp_tid,
                fr.field_region_tid AS reg_tid,
                COALESCE(fs.field_status_value, 1) AS st
         FROM {taxonomy_term_data} t
         LEFT JOIN {field_data_field_1c_id} f1 ON f1.entity_id = t.tid AND f1.entity_type = :et AND f1.deleted = 0 AND f1.delta = 0
         LEFT JOIN {field_data_field_inn} finn ON finn.entity_id = t.tid AND finn.entity_type = :et AND finn.deleted = 0 AND finn.delta = 0
         LEFT JOIN {field_data_field_client_group} fg ON fg.entity_id = t.tid AND fg.entity_type = :et AND fg.deleted = 0 AND fg.delta = 0
         LEFT JOIN {field_data_field_kccc_company} fc ON fc.entity_id = t.tid AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_region} fr ON fr.entity_id = t.tid AND fr.entity_type = :et AND fr.deleted = 0 AND fr.delta = 0
         LEFT JOIN {field_data_field_status} fs ON fs.entity_id = t.tid AND fs.entity_type = :et AND fs.deleted = 0 AND fs.delta = 0
         WHERE t.vid = :vid
         ORDER BY t.tid ASC',
        [':et' => 'taxonomy_term', ':vid' => $clientsVid]
      )->fetchAll();

      $batch = [];
      $batchTids = [];
      $batchExts = [];
      $batchComps = [];

      foreach ($rows as $row) {
        $tid = (int) $row->tid;
        $compId = $companyByTid[(int) ($row->comp_tid ?? 0)] ?? 0;
        $ext = $this->trunc(trim((string) ($row->ext_id ?? '')), 64);
        $regId = $regionMap[(int) ($row->reg_tid ?? 0)] ?? 0;

        $batch[] = [
          'company_id' => $compId,
          'source_system' => 'erp',
          'external_id' => $ext,
          'name' => $this->trunc(trim((string) $row->name), 255),
          'inn' => $this->trunc(trim((string) ($row->inn ?? '')), 32),
          'client_group' => $this->trunc(trim((string) ($row->client_group ?? '')), 128),
          'region_id' => $regId,
          'legacy_tid' => $tid,
          'is_active' => (int) $row->st ? 1 : 0,
        ];
        $batchTids[] = $tid;
        $batchExts[] = $ext;
        $batchComps[] = $compId;

        if (count($batch) >= 500) {
          $this->flushClientBatch($batch, $batchTids, $batchExts, $batchComps, $tdCompanyId, $map, $tdIndexByExt, $inserted);
          $batch = $batchTids = $batchExts = $batchComps = [];
        }
      }
      if ($batch !== []) {
        $this->flushClientBatch($batch, $batchTids, $batchExts, $batchComps, $tdCompanyId, $map, $tdIndexByExt, $inserted);
      }
    }

    if ($clientsTdVid > 0) {
      $rows = $legacy->query(
        'SELECT t.tid, t.name,
                fcid.field_client_id_value AS ext_id,
                fr.field_region_tid AS reg_tid,
                COALESCE(fs.field_status_value, 1) AS st
         FROM {taxonomy_term_data} t
         LEFT JOIN {field_data_field_client_id} fcid ON fcid.entity_id = t.tid AND fcid.entity_type = :et AND fcid.deleted = 0 AND fcid.delta = 0
         LEFT JOIN {field_data_field_region} fr ON fr.entity_id = t.tid AND fr.entity_type = :et AND fr.deleted = 0 AND fr.delta = 0
         LEFT JOIN {field_data_field_status} fs ON fs.entity_id = t.tid AND fs.entity_type = :et AND fs.deleted = 0 AND fs.delta = 0
         WHERE t.vid = :vid
         ORDER BY t.tid ASC',
        [':et' => 'taxonomy_term', ':vid' => $clientsTdVid]
      )->fetchAll();

      foreach ($rows as $row) {
        $tid = (int) $row->tid;
        $ext = $this->trunc(trim((string) ($row->ext_id ?? '')), 64);
        $regId = $regionMap[(int) ($row->reg_tid ?? 0)] ?? 0;

        if ($ext !== '' && isset($tdIndexByExt[$ext])) {
          $existingId = $tdIndexByExt[$ext]['id'];
          $map[$tid] = $existingId;
          if ($regId > 0 && $tdIndexByExt[$ext]['region_id'] === 0) {
            $this->database->update('puls_client')
              ->fields(['region_id' => $regId])
              ->condition('id', $existingId)
              ->execute();
            $tdIndexByExt[$ext]['region_id'] = $regId;
          }
          $merged++;
        }
        else {
          $newId = (int) $this->database->insert('puls_client')
            ->fields([
              'company_id' => $tdCompanyId,
              'source_system' => 'erp',
              'external_id' => $ext,
              'name' => $this->trunc(trim((string) $row->name), 255),
              'inn' => '',
              'client_group' => '',
              'region_id' => $regId,
              'legacy_tid' => $tid,
              'is_active' => (int) $row->st ? 1 : 0,
            ])
            ->execute();
          $map[$tid] = $newId;
          if ($ext !== '') {
            $tdIndexByExt[$ext] = ['id' => $newId, 'region_id' => $regId];
          }
          $inserted++;
        }
      }
    }

    return [
      'inserted' => $inserted,
      'merged' => $merged,
      'map' => $map,
    ];
  }

  /**
   * Пакетно записывает клиентов и обновляет карту соответствия.
   *
   * @param array<int, array<string, mixed>> $batch
   * @param array<int, int> $batchTids
   * @param array<int, string> $batchExts
   * @param array<int, int> $batchComps
   * @param array<int, int> $map
   * @param array<string, array{id: int, region_id: int}> $tdIndexByExt
   */
  private function flushClientBatch(
    array $batch,
    array $batchTids,
    array $batchExts,
    array $batchComps,
    int $tdCompanyId,
    array &$map,
    array &$tdIndexByExt,
    int &$inserted,
  ): void {
    $insert = $this->database->insert('puls_client')->fields(array_keys($batch[0]));
    foreach ($batch as $item) {
      $insert->values($item);
    }
    $firstId = (int) $insert->execute();

    // Получаем фактически присвоенные ID по legacy_tid (надёжнее при любом innodb_autoinc_lock_mode).
    $assigned = $this->database->select('puls_client', 'c')
      ->fields('c', ['legacy_tid', 'id', 'region_id'])
      ->condition('legacy_tid', $batchTids, 'IN')
      ->execute()
      ->fetchAllAssoc('legacy_tid');

    foreach ($batchTids as $idx => $tid) {
      $newId = isset($assigned[$tid]) ? (int) $assigned[$tid]->id : ($firstId + $idx);
      $map[$tid] = $newId;
      $ext = $batchExts[$idx];
      $compId = $batchComps[$idx];
      if ($ext !== '' && ($compId === $tdCompanyId || $compId === 0)) {
        $tdIndexByExt[$ext] = [
          'id' => $newId,
          'region_id' => isset($assigned[$tid]) ? (int) $assigned[$tid]->region_id : 0,
        ];
      }
      $inserted++;
    }
  }

  /**
   * Мигрирует номенклатуру (nomenklatura + nomenklatura_td) и проставляет is_excluded.
   *
   * @param array<int, int> $companyByTid
   * @param array<int, int> $clientMap
   *
   * @return array{inserted: int, merged: int, excluded: int, map: array<int, int>}
   */
  private function migrateNomenclature(
    Connection $legacy,
    int $nomVid,
    int $nomTdVid,
    array $companyByTid,
    int $tdCompanyId,
    array $clientMap,
  ): array {
    $map = [];
    $tdIndexByExt = [];
    $tdIndexByArt = [];
    $inserted = 0;
    $merged = 0;

    if ($nomVid > 0) {
      $rows = $legacy->query(
        'SELECT t.tid, t.name,
                f1.field_1c_id_value AS ext_id,
                fa.field_nom_artikul_value AS artikul,
                fu.field_nom_unit_value AS unit,
                fn.field_nom_nds_value AS nds,
                ft.field_nom_type_value AS nom_type,
                fcl.field_nom_client_tid AS client_tid,
                fc.field_kccc_company_tid AS comp_tid,
                COALESCE(fs.field_status_value, 1) AS st
         FROM {taxonomy_term_data} t
         LEFT JOIN {field_data_field_1c_id} f1 ON f1.entity_id = t.tid AND f1.entity_type = :et AND f1.deleted = 0 AND f1.delta = 0
         LEFT JOIN {field_data_field_nom_artikul} fa ON fa.entity_id = t.tid AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0
         LEFT JOIN {field_data_field_nom_unit} fu ON fu.entity_id = t.tid AND fu.entity_type = :et AND fu.deleted = 0 AND fu.delta = 0
         LEFT JOIN {field_data_field_nom_nds} fn ON fn.entity_id = t.tid AND fn.entity_type = :et AND fn.deleted = 0 AND fn.delta = 0
         LEFT JOIN {field_data_field_nom_type} ft ON ft.entity_id = t.tid AND ft.entity_type = :et AND ft.deleted = 0 AND ft.delta = 0
         LEFT JOIN {field_data_field_nom_client} fcl ON fcl.entity_id = t.tid AND fcl.entity_type = :et AND fcl.deleted = 0 AND fcl.delta = 0
         LEFT JOIN {field_data_field_kccc_company} fc ON fc.entity_id = t.tid AND fc.entity_type = :et AND fc.deleted = 0 AND fc.delta = 0
         LEFT JOIN {field_data_field_status} fs ON fs.entity_id = t.tid AND fs.entity_type = :et AND fs.deleted = 0 AND fs.delta = 0
         WHERE t.vid = :vid
         ORDER BY t.tid ASC',
        [':et' => 'taxonomy_term', ':vid' => $nomVid]
      )->fetchAll();

      $batch = [];
      $batchMeta = [];
      foreach ($rows as $row) {
        $tid = (int) $row->tid;
        $compId = $companyByTid[(int) ($row->comp_tid ?? 0)] ?? 0;
        $ext = $this->trunc(trim((string) ($row->ext_id ?? '')), 64);
        $art = $this->trunc(trim((string) ($row->artikul ?? '')), 64);
        $clientId = $clientMap[(int) ($row->client_tid ?? 0)] ?? 0;

        $batch[] = [
          'company_id' => $compId,
          'source_system' => 'erp',
          'external_id' => $ext,
          'artikul' => $art,
          'name' => $this->trunc(trim((string) $row->name), 255),
          'unit' => $this->sanitizeUnit($row->unit ?? ''),
          'nds' => $this->trunc(trim((string) ($row->nds ?? '')), 32),
          'nom_type' => $this->trunc(trim((string) ($row->nom_type ?? '')), 64),
          'client_id' => $clientId,
          'is_excluded' => 0,
          'legacy_tid' => $tid,
          'is_active' => (int) $row->st ? 1 : 0,
        ];
        $batchMeta[] = ['tid' => $tid, 'comp' => $compId, 'ext' => $ext, 'art' => $art];

        if (count($batch) >= 500) {
          $this->flushNomBatch($batch, $batchMeta, $tdCompanyId, $map, $tdIndexByExt, $tdIndexByArt, $inserted);
          $batch = $batchMeta = [];
        }
      }
      if ($batch !== []) {
        $this->flushNomBatch($batch, $batchMeta, $tdCompanyId, $map, $tdIndexByExt, $tdIndexByArt, $inserted);
      }
    }

    if ($nomTdVid > 0) {
      $rows = $legacy->query(
        'SELECT t.tid, t.name,
                f1.field_1c_id_value AS ext_id,
                fa.field_nom_artikul_value AS artikul,
                fu.field_nom_unit_value AS unit,
                fn.field_nom_nds_value AS nds,
                COALESCE(fs.field_status_value, 1) AS st
         FROM {taxonomy_term_data} t
         LEFT JOIN {field_data_field_1c_id} f1 ON f1.entity_id = t.tid AND f1.entity_type = :et AND f1.deleted = 0 AND f1.delta = 0
         LEFT JOIN {field_data_field_nom_artikul} fa ON fa.entity_id = t.tid AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0
         LEFT JOIN {field_data_field_nom_unit} fu ON fu.entity_id = t.tid AND fu.entity_type = :et AND fu.deleted = 0 AND fu.delta = 0
         LEFT JOIN {field_data_field_nom_nds} fn ON fn.entity_id = t.tid AND fn.entity_type = :et AND fn.deleted = 0 AND fn.delta = 0
         LEFT JOIN {field_data_field_status} fs ON fs.entity_id = t.tid AND fs.entity_type = :et AND fs.deleted = 0 AND fs.delta = 0
         WHERE t.vid = :vid
         ORDER BY t.tid ASC',
        [':et' => 'taxonomy_term', ':vid' => $nomTdVid]
      )->fetchAll();

      foreach ($rows as $row) {
        $tid = (int) $row->tid;
        $ext = $this->trunc(trim((string) ($row->ext_id ?? '')), 64);
        $art = $this->trunc(trim((string) ($row->artikul ?? '')), 64);

        if ($ext !== '' && isset($tdIndexByExt[$ext])) {
          $map[$tid] = $tdIndexByExt[$ext];
          $merged++;
        }
        elseif ($ext === '' && $art !== '' && isset($tdIndexByArt[$art])) {
          $map[$tid] = $tdIndexByArt[$art];
          $merged++;
        }
        else {
          $newId = (int) $this->database->insert('puls_nomenclature')
            ->fields([
              'company_id' => $tdCompanyId,
              'source_system' => 'erp',
              'external_id' => $ext,
              'artikul' => $art,
              'name' => $this->trunc(trim((string) $row->name), 255),
              'unit' => $this->sanitizeUnit($row->unit ?? ''),
              'nds' => $this->trunc(trim((string) ($row->nds ?? '')), 32),
              'nom_type' => '',
              'client_id' => 0,
              'is_excluded' => 0,
              'legacy_tid' => $tid,
              'is_active' => (int) $row->st ? 1 : 0,
            ])
            ->execute();
          $map[$tid] = $newId;
          if ($ext !== '') {
            $tdIndexByExt[$ext] = $newId;
          }
          if ($art !== '') {
            $tdIndexByArt[$art] = $newId;
          }
          $inserted++;
        }
      }
    }

    // Помечаем исключённые позиции ТД флагом is_excluded = 1.
    $excludedIds = [];
    foreach (self::EXCLUDED_TD_NOM_TIDS as $oldTid) {
      if (isset($map[$oldTid])) {
        $excludedIds[] = $map[$oldTid];
      }
    }
    $excludedIds = array_values(array_unique($excludedIds));
    if ($excludedIds !== []) {
      $this->database->update('puls_nomenclature')
        ->fields(['is_excluded' => 1])
        ->condition('id', $excludedIds, 'IN')
        ->execute();
    }

    return [
      'inserted' => $inserted,
      'merged' => $merged,
      'excluded' => count($excludedIds),
      'map' => $map,
    ];
  }

  /**
   * Пакетно записывает номенклатуру и индексирует записи ТД.
   *
   * @param array<int, array<string, mixed>> $batch
   * @param array<int, array<string, mixed>> $batchMeta
   * @param array<int, int> $map
   * @param array<string, int> $tdIndexByExt
   * @param array<string, int> $tdIndexByArt
   */
  private function flushNomBatch(
    array $batch,
    array $batchMeta,
    int $tdCompanyId,
    array &$map,
    array &$tdIndexByExt,
    array &$tdIndexByArt,
    int &$inserted,
  ): void {
    $insert = $this->database->insert('puls_nomenclature')->fields(array_keys($batch[0]));
    foreach ($batch as $item) {
      $insert->values($item);
    }
    $firstId = (int) $insert->execute();

    $tids = array_column($batchMeta, 'tid');
    $assigned = $this->database->select('puls_nomenclature', 'n')
      ->fields('n', ['legacy_tid', 'id'])
      ->condition('legacy_tid', $tids, 'IN')
      ->execute()
      ->fetchAllAssoc('legacy_tid');

    foreach ($batchMeta as $idx => $meta) {
      $tid = (int) $meta['tid'];
      $newId = isset($assigned[$tid]) ? (int) $assigned[$tid]->id : ($firstId + $idx);
      $map[$tid] = $newId;
      $compId = (int) $meta['comp'];
      if ($compId === $tdCompanyId || $compId === 0) {
        if ($meta['ext'] !== '') {
          $tdIndexByExt[$meta['ext']] = $newId;
        }
        if ($meta['art'] !== '') {
          $tdIndexByArt[$meta['art']] = $newId;
        }
      }
      $inserted++;
    }
  }

  /**
   * Очищает единицу измерения от битых ссылок 1С вида «<Объект не найден>».
   */
  private function sanitizeUnit(mixed $raw): string {
    $clean = trim((string) ($raw ?? ''));
    if ($clean === '' || str_contains($clean, '<Объект не найден>')) {
      return '';
    }
    return $this->trunc($clean, 32);
  }

  /**
   * Безопасно обрезает UTF-8 строку под размер колонки БД.
   */
  private function trunc(string $value, int $max): string {
    return mb_strlen($value, 'UTF-8') > $max ? mb_substr($value, 0, $max, 'UTF-8') : $value;
  }

}
