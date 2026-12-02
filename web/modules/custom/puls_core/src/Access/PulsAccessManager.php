<?php

declare(strict_types=1);

namespace Drupal\puls_core\Access;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\puls_core\Registry\SectionRegistry;
use Drupal\puls_core\Registry\WidgetRegistry;
use Drupal\puls_storage\Repository\CompanyRepository;

//<editor-fold defaultstate="collapsed" desc="Описание: строгий менеджер доступа по белому списку">
// Назначение: реализует правило «закрыто всё, что не разрешено явно» без флагов автооткрытия.
// Полный доступ имеет только роль administrator. Остальные пользователи получают доступ
// исключительно к предприятиям из puls_user_company и виджетам из puls_user_widget.
//</editor-fold>

/**
 * Сервис проверки и управления персональными правами доступа портала Puls.
 */
final class PulsAccessManager {

  /**
   * Внутризапросный кэш разрешённых компаний по UID.
   *
   * @var array<int, array<int, int>>
   */
  private array $userCompaniesCache = [];

  /**
   * Внутризапросный кэш разрешённых виджетов по UID.
   *
   * @var array<int, array<int, string>>
   */
  private array $userWidgetsCache = [];

  public function __construct(
    private readonly Connection $database,
    private readonly CompanyRepository $companyRepository,
    private readonly SectionRegistry $sectionRegistry,
    private readonly WidgetRegistry $widgetRegistry,
  ) {}

  /**
   * Сбрасывает внутренний кэш прав.
   */
  public function resetCache(): void {
    $this->userCompaniesCache = [];
    $this->userWidgetsCache = [];
  }

  /**
   * Определяет, является ли пользователь системным администратором.
   */
  public function isAdmin(AccountInterface $account): bool {
    return in_array('administrator', $account->getRoles(), TRUE)
      || $account->hasPermission('administer puls portal');
  }

  /**
   * Возвращает активные компании/контексты, для которых существуют виджеты дашборда.
   *
   * @return array<int, object>
   */
  public function getDashboardCompanies(): array {
    $allowed_codes = array_flip($this->widgetRegistry->getCompanyCodesWithWidgets());
    $result = [];
    foreach ($this->companyRepository->getAll(TRUE) as $id => $company) {
      if (isset($allowed_codes[(string) $company->code])) {
        $result[(int) $id] = $company;
      }
    }
    return $result;
  }

  /**
   * Возвращает список ID активных предприятий/контекстов, доступных пользователю.
   *
   * @return array<int, int>
   */
  public function getAllowedCompanyIds(AccountInterface $account): array {
    if ($account->isAnonymous()) {
      return [];
    }

    $active_companies = $this->getDashboardCompanies();
    if ($this->isAdmin($account)) {
      return array_map('intval', array_keys($active_companies));
    }

    $uid = (int) $account->id();
    if (!isset($this->userCompaniesCache[$uid])) {
      $rows = $this->database->select('puls_user_company', 'uc')
        ->fields('uc', ['company_id'])
        ->condition('uc.uid', $uid)
        ->execute()
        ->fetchCol();
      $allowed = [];
      foreach ($rows as $cid) {
        $cid_int = (int) $cid;
        if (isset($active_companies[$cid_int])) {
          $allowed[] = $cid_int;
        }
      }
      $this->userCompaniesCache[$uid] = $allowed;
    }

    return $this->userCompaniesCache[$uid];
  }

  /**
   * Возвращает объекты доступных пользователю предприятий, индексированные по ID.
   *
   * @return array<int, object>
   */
  public function getAllowedCompanies(AccountInterface $account): array {
    $ids = array_flip($this->getAllowedCompanyIds($account));
    $result = [];
    foreach ($this->getDashboardCompanies() as $id => $company) {
      if (isset($ids[(int) $id])) {
        $result[(int) $id] = $company;
      }
    }
    return $result;
  }

  /**
   * Проверяет доступ к конкретному предприятию/контексту.
   */
  public function canAccessCompany(AccountInterface $account, int $company_id): bool {
    return in_array($company_id, $this->getAllowedCompanyIds($account), TRUE);
  }

  /**
   * Возвращает список ID виджетов, доступных пользователю по белому списку.
   *
   * @return array<int, string>
   */
  public function getAllowedWidgetIds(AccountInterface $account): array {
    if ($account->isAnonymous()) {
      return [];
    }

    $all_widgets = $this->widgetRegistry->getAll();
    if ($this->isAdmin($account)) {
      return array_keys($all_widgets);
    }

    $uid = (int) $account->id();
    if (!isset($this->userWidgetsCache[$uid])) {
      $rows = $this->database->select('puls_user_widget', 'uw')
        ->fields('uw', ['widget_id'])
        ->condition('uw.uid', $uid)
        ->execute()
        ->fetchCol();
      $allowed = [];
      foreach ($rows as $wid) {
        if (isset($all_widgets[$wid])) {
          $allowed[] = $wid;
        }
      }
      $this->userWidgetsCache[$uid] = $allowed;
    }

    return $this->userWidgetsCache[$uid];
  }

  /**
   * Проверяет доступ пользователя к конкретному виджету.
   */
  public function canAccessWidget(AccountInterface $account, string $widget_id): bool {
    if ($account->isAnonymous()) {
      return FALSE;
    }
    if ($this->isAdmin($account)) {
      return $this->widgetRegistry->get($widget_id) !== NULL;
    }
    return in_array($widget_id, $this->getAllowedWidgetIds($account), TRUE);
  }

  /**
   * Проверяет право на редактирование ручных показателей и комментариев виджета.
   */
  public function canEditWidget(AccountInterface $account, string $widget_id, int $company_id): bool {
    if (!$account->hasPermission('edit puls manual data')) {
      return FALSE;
    }
    $widget = $this->widgetRegistry->get($widget_id);
    if (!$widget || empty($widget['editable'])) {
      return FALSE;
    }
    return $this->canAccessCompany($account, $company_id) && $this->canAccessWidget($account, $widget_id);
  }

  /**
   * Возвращает виджеты секции, разрешённые пользователю и применимые к выбранному предприятию.
   *
   * @return array<string, array<string, mixed>>
   */
  public function getAllowedWidgetsForSection(AccountInterface $account, string $section_id, ?string $company_code = NULL): array {
    if ($this->getAllowedCompanyIds($account) === []) {
      return [];
    }

    $allowed_map = array_flip($this->getAllowedWidgetIds($account));
    $result = [];

    foreach ($this->widgetRegistry->getBySection($section_id) as $widget_id => $widget) {
      if (!isset($allowed_map[$widget_id])) {
        continue;
      }
      if ($company_code !== NULL && !empty($widget['company_codes'])) {
        if (!in_array($company_code, $widget['company_codes'], TRUE)) {
          continue;
        }
      }
      $result[$widget_id] = $widget;
    }

    return $result;
  }

  /**
   * Возвращает доступные пользователю секции (при указании $company_code — только с виджетами этой компании).
   *
   * @return array<string, array<string, mixed>>
   */
  public function getAllowedSections(AccountInterface $account, ?string $company_code = NULL): array {
    if ($this->getAllowedCompanyIds($account) === []) {
      return [];
    }

    $allowed_widgets = array_flip($this->getAllowedWidgetIds($account));
    $allowed_section_ids = [];
    foreach ($this->widgetRegistry->getAll() as $widget_id => $widget) {
      if (!isset($allowed_widgets[$widget_id])) {
        continue;
      }
      if ($company_code !== NULL && !empty($widget['company_codes'])) {
        if (!in_array($company_code, $widget['company_codes'], TRUE)) {
          continue;
        }
      }
      $allowed_section_ids[$widget['section']] = TRUE;
    }

    $sections = [];
    foreach ($this->sectionRegistry->getAll() as $section_id => $section) {
      if (isset($allowed_section_ids[$section_id])) {
        $sections[$section_id] = $section;
      }
    }
    return $sections;
  }

  /**
   * Проверяет доступ к секции в целом (или в контексте конкретного предприятия).
   */
  public function canAccessSection(AccountInterface $account, string $section_id, ?string $company_code = NULL): bool {
    $sections = $this->getAllowedSections($account, $company_code);
    return isset($sections[$section_id]);
  }

  /**
   * Строит сгруппированную по доменам структуру навигации бокового меню.
   *
   * @return array<string, mixed>
   */
  public function getSidebarNavigation(AccountInterface $account, ?string $company_code = NULL): array {
    $allowed_sections = $this->getAllowedSections($account, $company_code);
    $groups = [];
    foreach ($this->sectionRegistry->getGroups() as $group_id => $group) {
      $items = [];
      foreach ($allowed_sections as $section) {
        if ($section['group'] === $group_id) {
          $items[] = $section;
        }
      }
      if ($items !== []) {
        $groups[] = [
          'id' => $group_id,
          'label' => $group['label'],
          'items' => $items,
        ];
      }
    }

    return [
      'grouped' => TRUE,
      'groups' => $groups,
    ];
  }

  /**
   * Сохраняет белый список компаний для указанного пользователя.
   *
   * @param array<int, int> $company_ids
   */
  public function setUserCompanies(int $uid, array $company_ids): void {
    $clean_ids = array_values(array_unique(array_filter(array_map('intval', $company_ids), static fn(int $id): bool => $id > 0)));
    $transaction = $this->database->startTransaction();
    try {
      $this->database->delete('puls_user_company')
        ->condition('uid', $uid)
        ->execute();
      if ($clean_ids !== []) {
        $insert = $this->database->insert('puls_user_company')->fields(['uid', 'company_id']);
        foreach ($clean_ids as $cid) {
          $insert->values(['uid' => $uid, 'company_id' => $cid]);
        }
        $insert->execute();
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $this->resetCache();
  }

  /**
   * Сохраняет белый список виджетов для указанного пользователя.
   *
   * @param array<int, string> $widget_ids
   */
  public function setUserWidgets(int $uid, array $widget_ids): void {
    $all_widgets = $this->widgetRegistry->getAll();
    $clean_ids = [];
    foreach ($widget_ids as $wid) {
      if (is_string($wid) && isset($all_widgets[$wid])) {
        $clean_ids[$wid] = $wid;
      }
    }

    $transaction = $this->database->startTransaction();
    try {
      $this->database->delete('puls_user_widget')
        ->condition('uid', $uid)
        ->execute();
      if ($clean_ids !== []) {
        $insert = $this->database->insert('puls_user_widget')->fields(['uid', 'widget_id']);
        foreach ($clean_ids as $wid) {
          $insert->values(['uid' => $uid, 'widget_id' => $wid]);
        }
        $insert->execute();
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $this->resetCache();
  }

  /**
   * Возвращает список UID пользователей, у которых открыто конкретное предприятие.
   *
   * @return array<int, int>
   */
  public function getUsersForCompany(int $company_id): array {
    $rows = $this->database->select('puls_user_company', 'uc')
      ->fields('uc', ['uid'])
      ->condition('uc.company_id', $company_id)
      ->execute()
      ->fetchCol();
    return array_map('intval', $rows);
  }

  /**
   * Массово обновляет список пользователей, имеющих доступ к конкретному предприятию.
   *
   * @param array<int, int> $uids
   */
  public function setCompanyUsers(int $company_id, array $uids): void {
    $clean_uids = array_values(array_unique(array_filter(array_map('intval', $uids), static fn(int $id): bool => $id > 0)));
    $transaction = $this->database->startTransaction();
    try {
      $this->database->delete('puls_user_company')
        ->condition('company_id', $company_id)
        ->execute();
      if ($clean_uids !== []) {
        $insert = $this->database->insert('puls_user_company')->fields(['uid', 'company_id']);
        foreach ($clean_uids as $uid) {
          $insert->values(['uid' => $uid, 'company_id' => $company_id]);
        }
        $insert->execute();
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $this->resetCache();
  }

  /**
   * Возвращает список UID пользователей, у которых открыт конкретный виджет.
   *
   * @return array<int, int>
   */
  public function getUsersForWidget(string $widget_id): array {
    $rows = $this->database->select('puls_user_widget', 'uw')
      ->fields('uw', ['uid'])
      ->condition('uw.widget_id', $widget_id)
      ->execute()
      ->fetchCol();
    return array_map('intval', $rows);
  }

  /**
   * Массово обновляет список пользователей, имеющих доступ к конкретному виджету.
   *
   * @param array<int, int> $uids
   */
  public function setWidgetUsers(string $widget_id, array $uids): void {
    if ($this->widgetRegistry->get($widget_id) === NULL) {
      throw new \InvalidArgumentException(sprintf('Неизвестный виджет "%s".', $widget_id));
    }

    $clean_uids = array_values(array_unique(array_filter(array_map('intval', $uids), static fn(int $id): bool => $id > 0)));
    $transaction = $this->database->startTransaction();
    try {
      $this->database->delete('puls_user_widget')
        ->condition('widget_id', $widget_id)
        ->execute();
      if ($clean_uids !== []) {
        $insert = $this->database->insert('puls_user_widget')->fields(['uid', 'widget_id']);
        foreach ($clean_uids as $uid) {
          $insert->values(['uid' => $uid, 'widget_id' => $widget_id]);
        }
        $insert->execute();
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $this->resetCache();
  }

  /**
   * Возвращает ID избранных виджетов пользователя (только из числа разрешённых).
   *
   * @return array<int, string>
   */
  public function getUserFavorites(AccountInterface $account): array {
    $uid = (int) $account->id();
    if ($uid <= 0) {
      return [];
    }
    $rows = $this->database->select('puls_user_favorite', 'uf')
      ->fields('uf', ['widget_id'])
      ->condition('uf.uid', $uid)
      ->orderBy('uf.sort_order', 'ASC')
      ->execute()
      ->fetchCol();

    $allowed = array_flip($this->getAllowedWidgetIds($account));
    return array_values(array_filter($rows, static fn(string $wid): bool => isset($allowed[$wid])));
  }

  /**
   * Переключает признак избранного виджета на главной странице Сводки.
   */
  public function toggleFavorite(int $uid, string $widget_id): bool {
    $exists = (bool) $this->database->select('puls_user_favorite', 'uf')
      ->fields('uf', ['widget_id'])
      ->condition('uf.uid', $uid)
      ->condition('uf.widget_id', $widget_id)
      ->execute()
      ->fetchField();

    if ($exists) {
      $this->database->delete('puls_user_favorite')
        ->condition('uid', $uid)
        ->condition('widget_id', $widget_id)
        ->execute();
      return FALSE;
    }

    $this->database->insert('puls_user_favorite')
      ->fields(['uid' => $uid, 'widget_id' => $widget_id, 'sort_order' => 0])
      ->execute();
    return TRUE;
  }

}
