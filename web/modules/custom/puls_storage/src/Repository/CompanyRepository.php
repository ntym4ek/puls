<?php

declare(strict_types=1);

namespace Drupal\puls_storage\Repository;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: репозиторий предприятий и выделенных бизнес-контекстов">
// Назначение: предоставляет кэшированный доступ к списку активных компаний холдинга
// и направлений верхнего уровня (включая Joy Premium как дочерний контекст СТРАДЫ).
//</editor-fold>

/**
 * Репозиторий предприятий и бизнес-контекстов портала Puls.
 */
final class CompanyRepository {

  /**
   * Внутризапросный кэш всех записей таблицы puls_company.
   *
   * @var array<int, object>|null
   */
  private ?array $allCache = NULL;

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * Сбрасывает внутризапросный кэш компаний.
   */
  public function resetCache(): void {
    $this->allCache = NULL;
  }

  /**
   * Возвращает все предприятия/контексты, отсортированные по sort_order.
   *
   * @return array<int, object>
   *   Ассоциативный массив объектов, индексированный по id.
   */
  public function getAll(bool $only_active = TRUE): array {
    if ($this->allCache === NULL) {
      $rows = $this->database->select('puls_company', 'c')
        ->fields('c')
        ->orderBy('sort_order', 'ASC')
        ->orderBy('id', 'ASC')
        ->execute()
        ->fetchAllAssoc('id');
      $this->allCache = $rows ?: [];
    }

    if (!$only_active) {
      return $this->allCache;
    }

    return array_filter($this->allCache, static fn(object $item): bool => (int) $item->is_active === 1);
  }

  /**
   * Находит компанию/контекст по ID.
   */
  public function getById(int $id): ?object {
    $all = $this->getAll(FALSE);
    return $all[$id] ?? NULL;
  }

  /**
   * Находит компанию/контекст по символьному коду (gk, td, ah, sm, st, jp, lb, ev).
   */
  public function getByCode(string $code): ?object {
    foreach ($this->getAll(FALSE) as $company) {
      if ($company->code === $code) {
        return $company;
      }
    }
    return NULL;
  }

  /**
   * Находит компанию по ИНН (для импорта из 1С).
   */
  public function getByInn(string $inn): ?object {
    $clean = trim($inn);
    if ($clean === '') {
      return NULL;
    }
    foreach ($this->getAll(FALSE) as $company) {
      if ((string) $company->inn === $clean) {
        return $company;
      }
    }
    return NULL;
  }

  /**
   * Находит компанию по legacy_tid из базы Drupal 7.
   */
  public function getByLegacyTid(int $legacy_tid): ?object {
    if ($legacy_tid <= 0) {
      return NULL;
    }
    foreach ($this->getAll(FALSE) as $company) {
      if ((int) $company->legacy_tid === $legacy_tid) {
        return $company;
      }
    }
    return NULL;
  }

  /**
   * Возвращает активные самостоятельные юридические лица холдинга (context_type = 'company').
   *
   * @return array<int, object>
   */
  public function getHoldingLegalEntities(): array {
    $result = [];
    foreach ($this->getAll(TRUE) as $id => $company) {
      if (($company->context_type ?? 'company') === 'company' && (int) ($company->parent_company_id ?? 0) === 0) {
        $result[(int) $id] = $company;
      }
    }
    return $result;
  }

  /**
   * Находит компанию по полному/краткому наименованию или текстовым вариантам из 1С/D7.
   */
  public function resolveByName(string $name): ?object {
    $lower = mb_strtolower(trim($name), 'UTF-8');
    if ($lower === '') {
      return NULL;
    }

    // Сначала ищем точное совпадение без учёта регистра по name и short_name.
    foreach ($this->getAll(FALSE) as $company) {
      if (
        mb_strtolower(trim((string) $company->name), 'UTF-8') === $lower
        || mb_strtolower(trim((string) $company->short_name), 'UTF-8') === $lower
      ) {
        return $company;
      }
    }

    // Fallback на эвристические шаблоны для произвольных строк из 1С/D7.
    $code = NULL;
    if (str_contains($lower, 'интер групп') || str_contains($lower, 'интергрупп')) {
      $code = 'ig';
    }
    elseif (str_contains($lower, 'регион 43') || str_contains($lower, 'регион43')) {
      $code = 'rg';
    }
    elseif (str_contains($lower, 'стимул')) {
      $code = 'sl';
    }
    elseif (str_contains($lower, 'сабреков')) {
      $code = 'sb';
    }
    elseif (str_contains($lower, 'агрохим') || str_contains($lower, 'кчз')) {
      $code = 'ah';
    }
    elseif (str_contains($lower, 'лубрикант') || str_contains($lower, 'lubricant')) {
      $code = 'lb';
    }
    elseif (str_contains($lower, 'страда') || str_contains($lower, 'стрáда')) {
      $code = 'st';
    }
    elseif (str_contains($lower, 'смола')) {
      $code = 'sm';
    }
    elseif (
      str_contains($lower, 'кчхк')
      || str_contains($lower, 'торговый дом')
      || str_contains($lower, 'торгов')
      || preg_match('/(?:^|[\s"«(])тд(?:$|[\s"»)])/u', $lower) === 1
    ) {
      $code = 'td';
    }
    elseif (preg_match('/(?:^|[\s"«(])(?:эва|ева)(?:$|[\s"»)])/u', $lower) === 1) {
      $code = 'ev';
    }

    return $code !== NULL ? $this->getByCode($code) : NULL;
  }

  /**
   * Возвращает эффективный ID юридического лица (для направлений вроде jp возвращает ID СТРАДЫ).
   */
  public function getEffectiveLegalEntityId(int $company_id): int {
    $company = $this->getById($company_id);
    if (!$company) {
      return 0;
    }
    return (int) $company->parent_company_id > 0 ? (int) $company->parent_company_id : (int) $company->id;
  }

}
