<?php

declare(strict_types=1);

namespace Drupal\puls_import\Service;

use Drupal\Core\Database\Connection;
use Drupal\puls_storage\Repository\CompanyRepository;

//<editor-fold defaultstate="collapsed" desc="Описание: вспомогательные функции парсинга и поиска справочников для импорта 1С">
// Назначение: разбор JSON без BOM, нормализация дат строго в UTC (dd.mm.YYYY, mm.YYYY, YYYY-mm-dd),
// парсинг числовых значений и идемпотентный поиск/создание записей в плоских таблицах справочников
// с внутрипакетным кэшированием и учётом автоматически созданных заглушек (missing_refs).
//</editor-fold>

/**
 * Хелпер преобразования дат/чисел и разрешения справочников при импорте 1С.
 */
final class ImportDataHelper {

  public const INN_TD = '4312138026';
  public const INN_AH = '4312128282';

  /**
   * Внутризапросный кэш компаний по ИНН и коду.
   *
   * @var array<string, object>
   */
  private array $companyByInnCache = [];

  /**
   * @var array<string, object>
   */
  private array $companyByCodeCache = [];

  /**
   * Внутризапросный кэш контрагентов по ключу "company_id:external_id".
   *
   * @var array<string, array{id: int, name: string, inn: string}>
   */
  private array $clientCache = [];

  /**
   * Внутризапросный кэш номенклатуры по артикулу ("company_id:artikul").
   *
   * @var array<string, int>
   */
  private array $nomByArtCache = [];

  /**
   * Внутризапросный кэш номенклатуры по external_id ("company_id:external_id").
   *
   * @var array<string, int>
   */
  private array $nomByExtCache = [];

  /**
   * Внутризапросный кэш направлений по ключу "source_system:external_id".
   *
   * @var array<string, int>
   */
  private array $directionByExtCache = [];

  /**
   * Внутризапросный кэш направлений по ключу "source_system:lowercase_name".
   *
   * @var array<string, int>
   */
  private array $directionByNameCache = [];

  /**
   * Внутризапросный кэш регионов по external_id.
   *
   * @var array<string, int>
   */
  private array $regionCache = [];

  /**
   * Внутризапросный кэш складов по external_id.
   *
   * @var array<string, int>
   */
  private array $warehouseCache = [];

  /**
   * Внутризапросный кэш культур по external_id.
   *
   * @var array<string, int>
   */
  private array $cultureCache = [];

  /**
   * Внутризапросный кэш статей расходов ДС по external_id.
   *
   * @var array<string, int>
   */
  private array $outcomeCategoryCache = [];

  /**
   * Внутризапросный кэш валют по ISO-коду.
   *
   * @var array<string, int>
   */
  private array $currencyCache = [];

  /**
   * Реестр созданных заглушек справочников за текущий пакет (для Self-Healing missing_refs).
   *
   * @var array<string, string>
   */
  private array $createdStubs = [];

  public function __construct(
    private readonly Connection $database,
    private readonly CompanyRepository $companyRepository,
  ) {}

  /**
   * Сбрасывает кэши и список автосозданных заглушек перед началом нового пакета.
   */
  public function resetBatchTracking(): void {
    $this->createdStubs = [];
    $this->clientCache = [];
    $this->nomByArtCache = [];
    $this->nomByExtCache = [];
    $this->directionByExtCache = [];
    $this->directionByNameCache = [];
    $this->regionCache = [];
    $this->warehouseCache = [];
    $this->cultureCache = [];
    $this->outcomeCategoryCache = [];
    $this->currencyCache = [];
  }

  /**
   * Возвращает список ссылок, по которым при обработке пакета были созданы заглушки.
   *
   * @return array<int, string>
   */
  public function getCreatedStubs(): array {
    return array_values($this->createdStubs);
  }

  /**
   * Фиксирует факт автосоздания заглушки справочника в рамках пакета.
   */
  private function recordStub(string $type, string $ref): void {
    $key = $type . ':' . $ref;
    $this->createdStubs[$key] = $key;
  }

  /**
   * Декодирует JSON-строку со снятием UTF-8 BOM.
   *
   * @return array<string, mixed>
   */
  public function decodeJson(string $raw): array {
    $clean = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
    $decoded = json_decode($clean, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
      throw new \RuntimeException('Корневой узел JSON должен быть объектом или массивом.');
    }
    return $decoded;
  }

  /**
   * Преобразует строку даты из формата 1С в ISO 'Y-m-d' строго в UTC.
   */
  public function parseDate(mixed $raw): ?string {
    $ts = $this->parseDateTimeTs($raw);
    return $ts > 0 ? gmdate('Y-m-d', $ts) : NULL;
  }

  /**
   * Преобразует дату/время из 1С в Unix timestamp (UTC).
   */
  public function parseDateTimeTs(mixed $raw): int {
    if ($raw === NULL || $raw === '') {
      return 0;
    }
    if (is_int($raw) || (is_string($raw) && ctype_digit(trim($raw)))) {
      $val = (int) trim((string) $raw);
      return $val > 0 ? $val : 0;
    }

    $str = trim((string) $raw);
    if ($str === '') {
      return 0;
    }

    // Формат dd.mm.YYYY HH:ii:ss или dd.mm.YYYY.
    if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})(?:\s+(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?$/', $str, $m)) {
      $hour = isset($m[4]) ? (int) $m[4] : 0;
      $min = isset($m[5]) ? (int) $m[5] : 0;
      $sec = isset($m[6]) ? (int) $m[6] : 0;
      return gmmktime($hour, $min, $sec, (int) $m[2], (int) $m[1], (int) $m[3]) ?: 0;
    }

    // Формат mm.YYYY -> первое число месяца.
    if (preg_match('/^(\d{1,2})\.(\d{4})$/', $str, $m)) {
      return gmmktime(0, 0, 0, (int) $m[1], 1, (int) $m[2]) ?: 0;
    }

    // Формат YYYY-mm (ISO месяц) -> первое число месяца.
    if (preg_match('/^(\d{4})-(\d{2})$/', $str, $m)) {
      return gmmktime(0, 0, 0, (int) $m[2], 1, (int) $m[1]) ?: 0;
    }

    // Формат YYYY-mm-dd (ISO).
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T\s](\d{2}):(\d{2})(?::(\d{2}))?)?/', $str, $m)) {
      $hour = isset($m[4]) ? (int) $m[4] : 0;
      $min = isset($m[5]) ? (int) $m[5] : 0;
      $sec = isset($m[6]) ? (int) $m[6] : 0;
      return gmmktime($hour, $min, $sec, (int) $m[2], (int) $m[3], (int) $m[1]) ?: 0;
    }

    $ts = strtotime($str . ' UTC');
    return $ts !== FALSE ? (int) $ts : 0;
  }

  /**
   * Нормализует строковое или числовое представление суммы/количества.
   */
  public function parseNumber(mixed $raw): float {
    if ($raw === NULL || $raw === '') {
      return 0.0;
    }
    if (is_int($raw) || is_float($raw)) {
      return (float) $raw;
    }
    $clean = str_replace(["\u{00A0}", "\u{202F}", ' '], '', trim((string) $raw));
    $clean = str_replace(',', '.', $clean);
    return is_numeric($clean) ? (float) $clean : 0.0;
  }

  /**
   * Конвертирует тип записи 1С (1/2/3 или string) в ('plan'|'fact'|'deal').
   */
  public function resolveRecordType(mixed $raw, string $default = 'fact'): string {
    if ($raw === NULL || $raw === '') {
      return $default;
    }
    $val = strtolower(trim((string) $raw));
    return match ($val) {
      '1', 'plan' => 'plan',
      '2', 'fact' => 'fact',
      '3', 'deal' => 'deal',
      default => $default,
    };
  }

  /**
   * Находит активную компанию по ИНН.
   */
  public function resolveCompanyByInn(?string $inn): ?object {
    $innClean = trim((string) $inn);
    if ($innClean === '') {
      return NULL;
    }
    if (isset($this->companyByInnCache[$innClean])) {
      return $this->companyByInnCache[$innClean];
    }

    foreach ($this->companyRepository->getAll(FALSE) as $company) {
      if ((string) ($company->inn ?? '') === $innClean) {
        $this->companyByInnCache[$innClean] = $company;
        return $company;
      }
    }
    return NULL;
  }

  /**
   * Находит компанию по коду (gk, td, ah, sm, st, lb, ev, jp).
   */
  public function resolveCompanyByCode(string $code): ?object {
    $codeClean = strtolower(trim($code));
    if ($codeClean === '') {
      return NULL;
    }
    if (isset($this->companyByCodeCache[$codeClean])) {
      return $this->companyByCodeCache[$codeClean];
    }

    $company = $this->companyRepository->getByCode($codeClean);
    if ($company) {
      $this->companyByCodeCache[$codeClean] = $company;
    }
    return $company;
  }

  /**
   * Возвращает первый и следующий месяц (Y-m-d) для диапазонного удаления.
   *
   * @return array{start: string, next: string}|null
   */
  public function resolveMonthBounds(mixed $raw): ?array {
    $ts = $this->parseDateTimeTs($raw);
    if ($ts <= 0) {
      return NULL;
    }
    $year = (int) gmdate('Y', $ts);
    $month = (int) gmdate('n', $ts);
    $startTs = gmmktime(0, 0, 0, $month, 1, $year);
    $nextTs = gmmktime(0, 0, 0, $month + 1, 1, $year);
    return [
      'start' => gmdate('Y-m-d', $startTs),
      'next' => gmdate('Y-m-d', $nextTs),
    ];
  }

  /**
   * Находит компанию по текстовому наименованию или варианту написания из 1С/D7.
   */
  public function resolveCompanyByName(string $name): ?object {
    return $this->companyRepository->resolveByName($name);
  }

  /**
   * Очищает единицу измерения от битых ссылок 1С вида «<Объект не найден>».
   */
  public function sanitizeUnit(string $raw): string {
    $clean = trim($raw);
    if ($clean === '' || str_contains($clean, '<Объект не найден>')) {
      return '';
    }
    return mb_substr($clean, 0, 32);
  }

  /**
   * Отсекает некорректные сроки годности (ранее 1990 или позднее 2050 года).
   */
  public function sanitizeExpDate(?string $date): ?string {
    if ($date === NULL || $date === '' || $date < '1990-01-01' || $date > '2050-12-31') {
      return NULL;
    }
    return $date;
  }

  /**
   * Находит ID контрагента по (company_id, external_id) или создаёт при необходимости.
   *
   * При передаче непустых name/inn обновляет отсутствующие или изменившиеся реквизиты.
   */
  public function resolveOrCreateClientId(
    int $companyId,
    string $externalId,
    string $name = '',
    string $source = 'erp',
    bool $createIfMissing = TRUE,
    string $inn = '',
  ): int {
    $ext = trim($externalId);
    if ($ext === '' || $companyId <= 0) {
      return 0;
    }

    $cleanName = mb_substr(trim($name), 0, 255);
    $cleanInn = mb_substr(trim($inn), 0, 32);
    $cacheKey = $companyId . ':' . $ext;

    if (!isset($this->clientCache[$cacheKey])) {
      $row = $this->database->select('puls_client', 'c')
        ->fields('c', ['id', 'name', 'inn'])
        ->condition('company_id', $companyId)
        ->condition('external_id', $ext)
        ->range(0, 1)
        ->execute()
        ->fetchObject();

      if ($row) {
        $this->clientCache[$cacheKey] = [
          'id' => (int) $row->id,
          'name' => trim((string) ($row->name ?? '')),
          'inn' => trim((string) ($row->inn ?? '')),
        ];
      }
    }

    if (isset($this->clientCache[$cacheKey])) {
      $cached = $this->clientCache[$cacheKey];
      $updates = [];

      if ($cleanName !== '' && ($cached['name'] === '' || $cached['name'] === $ext)) {
        $updates['name'] = $cleanName;
        $cached['name'] = $cleanName;
      }
      if ($cleanInn !== '' && $cleanInn !== $cached['inn']) {
        $updates['inn'] = $cleanInn;
        $cached['inn'] = $cleanInn;
      }

      if ($updates !== []) {
        $this->database->update('puls_client')
          ->fields($updates)
          ->condition('id', $cached['id'])
          ->execute();
        $this->clientCache[$cacheKey] = $cached;
      }

      return $cached['id'];
    }

    if (!$createIfMissing) {
      return 0;
    }

    $finalName = $cleanName !== '' ? $cleanName : $ext;
    $newId = (int) $this->database->insert('puls_client')
      ->fields([
        'company_id' => $companyId,
        'source_system' => $source,
        'external_id' => mb_substr($ext, 0, 64),
        'name' => $finalName,
        'inn' => $cleanInn,
        'client_group' => '',
        'region_id' => 0,
        'legacy_tid' => 0,
        'is_active' => 1,
      ])
      ->execute();

    $this->clientCache[$cacheKey] = [
      'id' => $newId,
      'name' => $finalName,
      'inn' => $cleanInn,
    ];

    if ($cleanName === '') {
      $this->recordStub('client', $ext);
    }

    return $newId;
  }

  /**
   * Находит ID номенклатуры по (company_id, external_id) либо по артикулу.
   */
  public function resolveOrCreateNomenclatureId(
    int $companyId,
    string $externalId = '',
    string $artikul = '',
    string $name = '',
    string $source = 'erp',
    bool $createIfMissing = TRUE,
  ): int {
    $ext = trim($externalId);
    $art = trim($artikul);
    if ($companyId <= 0 || ($ext === '' && $art === '')) {
      return 0;
    }

    if ($art !== '') {
      $artKey = $companyId . ':' . $art;
      if (isset($this->nomByArtCache[$artKey])) {
        return $this->nomByArtCache[$artKey];
      }
      $id = $this->database->select('puls_nomenclature', 'n')
        ->fields('n', ['id'])
        ->condition('company_id', $companyId)
        ->condition('artikul', $art)
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($id) {
        $this->nomByArtCache[$artKey] = (int) $id;
        return (int) $id;
      }
    }

    if ($ext !== '') {
      $extKey = $companyId . ':' . $ext;
      if (isset($this->nomByExtCache[$extKey])) {
        return $this->nomByExtCache[$extKey];
      }
      $id = $this->database->select('puls_nomenclature', 'n')
        ->fields('n', ['id'])
        ->condition('company_id', $companyId)
        ->condition('external_id', $ext)
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($id) {
        $this->nomByExtCache[$extKey] = (int) $id;
        return (int) $id;
      }
    }

    if (!$createIfMissing) {
      return 0;
    }

    $cleanName = trim($name);
    $newId = (int) $this->database->insert('puls_nomenclature')
      ->fields([
        'company_id' => $companyId,
        'source_system' => $source,
        'external_id' => mb_substr($ext, 0, 64),
        'artikul' => mb_substr($art, 0, 64),
        'name' => mb_substr($cleanName !== '' ? $cleanName : ($art !== '' ? $art : $ext), 0, 255),
        'unit' => '',
        'nds' => '',
        'nom_type' => '',
        'client_id' => 0,
        'is_excluded' => 0,
        'legacy_tid' => 0,
        'is_active' => 1,
      ])
      ->execute();

    if ($art !== '') {
      $this->nomByArtCache[$companyId . ':' . $art] = $newId;
    }
    if ($ext !== '') {
      $this->nomByExtCache[$companyId . ':' . $ext] = $newId;
    }
    if ($cleanName === '') {
      $this->recordStub('nomenclature', $ext !== '' ? $ext : $art);
    }

    return $newId;
  }

  /**
   * Находит ID направления по external_id и source_system или создаёт.
   */
  public function resolveOrCreateDirectionId(
    string $externalId,
    string $name = '',
    int $companyId = 0,
    string $source = 'buh',
  ): int {
    $ext = trim($externalId);
    if ($ext === '') {
      return 0;
    }

    $cacheKey = $source . ':' . $ext;
    if (isset($this->directionByExtCache[$cacheKey])) {
      return $this->directionByExtCache[$cacheKey];
    }

    $id = $this->database->select('puls_direction', 'd')
      ->fields('d', ['id'])
      ->condition('source_system', $source)
      ->condition('external_id', $ext)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($id) {
      $this->directionByExtCache[$cacheKey] = (int) $id;
      return (int) $id;
    }

    $cleanName = trim($name);
    $newId = (int) $this->database->insert('puls_direction')
      ->fields([
        'company_id' => $companyId,
        'source_system' => $source,
        'external_id' => mb_substr($ext, 0, 64),
        'name' => mb_substr($cleanName !== '' ? $cleanName : $ext, 0, 255),
        'sort_order' => 0,
        'legacy_tid' => 0,
        'is_active' => 1,
      ])
      ->execute();

    $this->directionByExtCache[$cacheKey] = $newId;
    if ($cleanName === '') {
      $this->recordStub('direction', $ext);
    }

    return $newId;
  }

  /**
   * Находит ID направления по названию и source_system (без учёта регистра) или создаёт.
   */
  public function resolveOrCreateDirectionByName(
    string $name,
    string $source = 'erp',
    int $companyId = 0,
  ): int {
    $clean = trim($name);
    if ($clean === '') {
      return 0;
    }

    $lower = mb_strtolower($clean, 'UTF-8');
    $cacheKey = $source . ':' . $lower;
    if (isset($this->directionByNameCache[$cacheKey])) {
      return $this->directionByNameCache[$cacheKey];
    }

    $rows = $this->database->select('puls_direction', 'd')
      ->fields('d', ['id', 'name', 'is_active'])
      ->condition('source_system', $source)
      ->execute()
      ->fetchAll();

    foreach ($rows as $row) {
      if (mb_strtolower(trim((string) $row->name), 'UTF-8') === $lower) {
        $id = (int) $row->id;
        if ((int) $row->is_active !== 1) {
          $this->database->update('puls_direction')
            ->fields(['is_active' => 1])
            ->condition('id', $id)
            ->execute();
        }
        $this->directionByNameCache[$cacheKey] = $id;
        return $id;
      }
    }

    $id = (int) $this->database->insert('puls_direction')
      ->fields([
        'company_id' => $companyId,
        'source_system' => $source,
        'external_id' => '',
        'name' => mb_substr($clean, 0, 255),
        'sort_order' => 0,
        'legacy_tid' => 0,
        'is_active' => 1,
      ])
      ->execute();

    $this->directionByNameCache[$cacheKey] = $id;
    return $id;
  }

  /**
   * Находит ID региона по external_id или создаёт.
   */
  public function resolveOrCreateRegionId(string $externalId, string $name = ''): int {
    $ext = trim($externalId);
    if ($ext === '') {
      return 0;
    }

    if (isset($this->regionCache[$ext])) {
      return $this->regionCache[$ext];
    }

    $id = $this->database->select('puls_region', 'r')
      ->fields('r', ['id'])
      ->condition('external_id', $ext)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($id) {
      $this->regionCache[$ext] = (int) $id;
      return (int) $id;
    }

    $cleanName = trim($name);
    $newId = (int) $this->database->insert('puls_region')
      ->fields([
        'parent_id' => 0,
        'source_system' => 'erp',
        'external_id' => mb_substr($ext, 0, 64),
        'name' => mb_substr($cleanName !== '' ? $cleanName : $ext, 0, 255),
        'legacy_tid' => 0,
        'is_active' => 1,
      ])
      ->execute();

    $this->regionCache[$ext] = $newId;
    if ($cleanName === '') {
      $this->recordStub('region', $ext);
    }

    return $newId;
  }

  /**
   * Находит ID склада по external_id или создаёт.
   */
  public function resolveOrCreateWarehouseId(string $externalId, int $companyId = 0, string $name = ''): int {
    $ext = trim($externalId);
    if ($ext === '') {
      return 0;
    }

    if (isset($this->warehouseCache[$ext])) {
      return $this->warehouseCache[$ext];
    }

    $id = $this->database->select('puls_warehouse', 'w')
      ->fields('w', ['id'])
      ->condition('external_id', $ext)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($id) {
      $this->warehouseCache[$ext] = (int) $id;
      return (int) $id;
    }

    $cleanName = trim($name);
    $newId = (int) $this->database->insert('puls_warehouse')
      ->fields([
        'company_id' => $companyId,
        'source_system' => 'erp',
        'external_id' => mb_substr($ext, 0, 64),
        'name' => mb_substr($cleanName !== '' ? $cleanName : $ext, 0, 255),
        'legacy_tid' => 0,
        'is_active' => 1,
      ])
      ->execute();

    $this->warehouseCache[$ext] = $newId;
    if ($cleanName === '') {
      $this->recordStub('warehouse', $ext);
    }

    return $newId;
  }

  /**
   * Находит ID культуры по external_id или создаёт.
   */
  public function resolveOrCreateCultureId(string $externalId, string $name = ''): int {
    $ext = trim($externalId);
    if ($ext === '') {
      return 0;
    }

    if (isset($this->cultureCache[$ext])) {
      return $this->cultureCache[$ext];
    }

    $id = $this->database->select('puls_culture', 'cu')
      ->fields('cu', ['id'])
      ->condition('external_id', $ext)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($id) {
      $this->cultureCache[$ext] = (int) $id;
      return (int) $id;
    }

    $cleanName = trim($name);
    $newId = (int) $this->database->insert('puls_culture')
      ->fields([
        'source_system' => 'erp',
        'external_id' => mb_substr($ext, 0, 64),
        'name' => mb_substr($cleanName !== '' ? $cleanName : $ext, 0, 255),
        'legacy_tid' => 0,
        'is_active' => 1,
      ])
      ->execute();

    $this->cultureCache[$ext] = $newId;
    if ($cleanName === '') {
      $this->recordStub('culture', $ext);
    }

    return $newId;
  }

  /**
   * Находит ID статьи расходов ДС по external_id или создаёт.
   */
  public function resolveOrCreateOutcomeCategoryId(string $externalId, int $companyId = 0, string $name = ''): int {
    $ext = trim($externalId);
    if ($ext === '') {
      return 0;
    }

    if (isset($this->outcomeCategoryCache[$ext])) {
      return $this->outcomeCategoryCache[$ext];
    }

    $id = $this->database->select('puls_outcome_category', 'oc')
      ->fields('oc', ['id'])
      ->condition('external_id', $ext)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($id) {
      $this->outcomeCategoryCache[$ext] = (int) $id;
      return (int) $id;
    }

    $cleanName = trim($name);
    $newId = (int) $this->database->insert('puls_outcome_category')
      ->fields([
        'company_id' => $companyId,
        'source_system' => 'buh',
        'external_id' => mb_substr($ext, 0, 64),
        'name' => mb_substr($cleanName !== '' ? $cleanName : $ext, 0, 255),
        'legacy_tid' => 0,
        'is_active' => 1,
      ])
      ->execute();

    $this->outcomeCategoryCache[$ext] = $newId;
    if ($cleanName === '') {
      $this->recordStub('outcome_category', $ext);
    }

    return $newId;
  }

  /**
   * Находит или создаёт валюту по ISO-коду (RUB, CNY, USD и т.п.).
   */
  public function resolveOrCreateCurrencyId(string $isoCode, string $name = ''): int {
    $iso = strtoupper(trim($isoCode));
    if ($iso === '' && $name !== '') {
      $iso = strtoupper(mb_substr(trim($name), 0, 8));
    }
    if ($iso === '') {
      return 0;
    }

    if (isset($this->currencyCache[$iso])) {
      return $this->currencyCache[$iso];
    }

    $id = $this->database->select('puls_currency', 'c')
      ->fields('c', ['id'])
      ->condition('iso_code', $iso)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if ($id) {
      $this->currencyCache[$iso] = (int) $id;
      return (int) $id;
    }

    $newId = (int) $this->database->insert('puls_currency')
      ->fields([
        'iso_code' => mb_substr($iso, 0, 8),
        'name' => mb_substr(trim($name) !== '' ? trim($name) : $iso, 0, 64),
        'legacy_tid' => 0,
      ])
      ->execute();

    $this->currencyCache[$iso] = $newId;
    return $newId;
  }

}
