<?php

declare(strict_types=1);

namespace Drupal\puls_migrate_d7\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_core\Registry\WidgetRegistry;
use Drupal\puls_storage\Repository\CompanyRepository;
use Drupal\user\Entity\User;
use Drupal\user\UserDataInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: мигратор активных пользователей, паролей и белого списка прав">
// Назначение: переносит только активные учётные записи (status = 1, uid > 1), сохраняет
// оригинальные хеши паролей Drupal 7 ($S$...) для бесшовной работы через core/phpass и
// преобразует комбинацию из 12 старых ролей в белый список puls_user_company / puls_user_widget
// с жёсткой привязкой Joy Premium (jp) к роли strada user и запретом передачи к trade_house user.
//</editor-fold>

/**
 * Сервис миграции пользователей и конвертации ролевой модели Drupal 7 -> Puls.
 */
final class UserMigrator {

  /**
   * Полные роли компаний/холдинга, которым в Puls назначается роль analyst.
   *
   * @var array<int, string>
   */
  private const COMPANY_ANALYST_ROLES = [
    'trade_house user',
    'agrohimikat user',
    'lubricants user',
    'eva user',
    'strada user',
    'smola user',
    'group user',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LanguageManagerInterface $languageManager,
    private readonly CompanyRepository $companyRepository,
    private readonly WidgetRegistry $widgetRegistry,
    private readonly PulsAccessManager $accessManager,
    private readonly UserDataInterface $userData,
  ) {}

  /**
   * Выполняет перенос активных пользователей и маппинг прав белого списка.
   *
   * @param \Drupal\Core\Database\Connection $legacy
   *   Подключение к базе данных Drupal 7.
   * @param bool $preserveAccess
   *   Если TRUE — для уже существующих в D11 пользователей матрица прав не перезаписывается.
   * @param bool $overwritePasswords
   *   Если TRUE — принудительно перезаписывает даже уже обновлённый в D11 $2y$-хеш.
   * @param bool $syncBlocked
   *   Если TRUE — если ранее перенесённый аккаунт стал status=0 в D7, блокирует его в D11.
   *
   * @return array<string, mixed>
   */
  public function migrate(
    Connection $legacy,
    bool $preserveAccess = FALSE,
    bool $overwritePasswords = FALSE,
    bool $syncBlocked = TRUE,
  ): array {
    $started = microtime(TRUE);
    $storage = $this->entityTypeManager->getStorage('user');
    $defaultLang = $this->languageManager->getDefaultLanguage()->getId() ?: 'en';

    // Карта ролей всех пользователей из Drupal 7: uid => [rid => name].
    $rolesByUid = [];
    $roleRows = $legacy->query(
      'SELECT ur.uid, r.rid, r.name FROM {users_roles} ur INNER JOIN {role} r ON r.rid = ur.rid'
    )->fetchAll();
    foreach ($roleRows as $rr) {
      $rolesByUid[(int) $rr->uid][(int) $rr->rid] = trim((string) $rr->name);
    }

    // Предзагрузка кодов компаний => id.
    $companyIdByCode = [];
    foreach ($this->companyRepository->getAll(FALSE) as $company) {
      $companyIdByCode[$company->code] = (int) $company->id;
    }

    $users = $legacy->query(
      'SELECT uid, name, mail, pass, status, created, access, login, init FROM {users} WHERE uid > 1 ORDER BY uid ASC'
    )->fetchAll();

    $summary = [
      'created' => 0,
      'updated' => 0,
      'skipped_blocked' => 0,
      'blocked_synced' => 0,
      'access_synced' => 0,
      'access_preserved' => 0,
      'passwords_written' => 0,
      'blocked_names' => [],
      'uid1_email_collision' => NULL,
      'elapsed_sec' => 0.0,
    ];

    $uid1Mail = strtolower((string) ($this->database->query('SELECT mail FROM {users_field_data} WHERE uid = 1 AND default_langcode = 1')->fetchField() ?: ''));

    foreach ($users as $row) {
      $d7Uid = (int) $row->uid;
      $name = trim((string) $row->name);
      $mail = trim((string) $row->mail);
      if ($name === '') {
        continue;
      }

      $existing = $this->findExistingD11User($mail, $name);

      // Отключённых пользователей (status = 0) в Puls НЕ переносим.
      if ((int) $row->status !== 1) {
        $summary['skipped_blocked']++;
        $summary['blocked_names'][] = sprintf('%s (d7_uid=%d)', $name, $d7Uid);

        if ($syncBlocked && $existing !== NULL && (int) $existing->id() > 1) {
          if ($existing->isActive()) {
            $existing->block();
            $existing->save();
            $summary['blocked_synced']++;
          }
          $this->accessManager->setUserCompanies((int) $existing->id(), []);
          $this->accessManager->setUserWidgets((int) $existing->id(), []);
        }
        continue;
      }

      if ($uid1Mail !== '' && $mail !== '' && strtolower($mail) === $uid1Mail) {
        $summary['uid1_email_collision'] = sprintf(
          'Учётная запись D7 "%s" (uid=%d) использует E-Mail "%s", совпадающий с E-Mail суперадминистратора uid=1 в puls.local.',
          $name,
          $d7Uid,
          $mail
        );
      }

      $d7Roles = $rolesByUid[$d7Uid] ?? [];
      $isNew = ($existing === NULL);

      $targetRole = $this->resolveSystemRole($d7Roles);
      if ($isNew) {
        $user = User::create([
          'name' => $name,
          'mail' => $mail,
          'status' => 1,
          'created' => (int) $row->created > 0 ? (int) $row->created : time(),
          'access' => (int) $row->access,
          'login' => (int) $row->login,
          'init' => trim((string) $row->init) !== '' ? trim((string) $row->init) : $mail,
          'langcode' => $defaultLang,
          'preferred_langcode' => $defaultLang,
          'preferred_admin_langcode' => $defaultLang,
          'timezone' => 'Europe/Moscow',
        ]);
      }
      else {
        $user = $existing;
        $user->setUsername($name);
        if ($mail !== '') {
          $user->setEmail($mail);
        }
        $user->activate();
      }

      // Синхронизируем системную роль тройки (authenticated / analyst / administrator).
      $user->removeRole('administrator');
      $user->removeRole('analyst');
      if ($targetRole !== 'authenticated') {
        $user->addRole($targetRole);
      }

      // Сохраняем без передачи pass, чтобы не вызвать двойное хеширование.
      $user->save();
      $newUid = (int) $user->id();

      if ($isNew) {
        $summary['created']++;
      }
      else {
        $summary['updated']++;
      }

      // Записываем оригинальный хеш пароля Drupal 7 ($S$...) напрямую в users_field_data.
      $d7Pass = (string) $row->pass;
      if ($d7Pass !== '') {
        $currentPass = (string) ($this->database->query(
          'SELECT pass FROM {users_field_data} WHERE uid = :uid AND default_langcode = 1',
          [':uid' => $newUid]
        )->fetchField() ?: '');

        $shouldWritePass = $overwritePasswords
          || $currentPass === ''
          || str_starts_with($currentPass, '$S$');

        if ($shouldWritePass && $currentPass !== $d7Pass) {
          $this->database->update('users_field_data')
            ->fields(['pass' => $d7Pass])
            ->condition('uid', $newUid)
            ->execute();
          $storage->resetCache([$newUid]);
          $summary['passwords_written']++;
        }
      }

      // Сохраняем исходные роли D7 (в т.ч. dep_2a user для будущего модуля puls_tracker).
      $this->userData->set('puls_core', $newUid, 'legacy_d7_uid', $d7Uid);
      $this->userData->set('puls_core', $newUid, 'legacy_d7_roles', array_values($d7Roles));

      // Для administrator белый список таблиц не используется (открыто всё через isAdmin).
      if ($targetRole === 'administrator') {
        continue;
      }

      if ($preserveAccess && !$isNew) {
        $summary['access_preserved']++;
        continue;
      }

      $mapped = $this->mapLegacyRolesToWhitelist($d7Roles, $companyIdByCode);
      $this->accessManager->setUserCompanies($newUid, $mapped['company_ids']);
      $this->accessManager->setUserWidgets($newUid, $mapped['widget_ids']);
      $summary['access_synced']++;
    }

    $summary['elapsed_sec'] = round(microtime(TRUE) - $started, 2);
    return $summary;
  }

  /**
   * Ищет существующую учётную запись в D11 (строго с uid > 1) по email или логину.
   */
  private function findExistingD11User(string $mail, string $name): ?User {
    $storage = $this->entityTypeManager->getStorage('user');

    if ($mail !== '') {
      $uids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('uid', 1, '>')
        ->condition('mail', $mail)
        ->range(0, 1)
        ->execute();
      if ($uids !== []) {
        $loaded = $storage->load((int) reset($uids));
        if ($loaded instanceof User) {
          return $loaded;
        }
      }
    }

    $uids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', 1, '>')
      ->condition('name', $name)
      ->range(0, 1)
      ->execute();
    if ($uids !== []) {
      $loaded = $storage->load((int) reset($uids));
      if ($loaded instanceof User) {
        return $loaded;
      }
    }

    return NULL;
  }

  /**
   * Определяет системную роль Drupal 11 по набору ролей из Drupal 7.
   *
   * @param array<int, string> $d7Roles
   */
  private function resolveSystemRole(array $d7Roles): string {
    if (isset($d7Roles[3]) || in_array('administrator', $d7Roles, TRUE)) {
      return 'administrator';
    }
    foreach ($d7Roles as $roleName) {
      if (in_array($roleName, self::COMPANY_ANALYST_ROLES, TRUE)) {
        return 'analyst';
      }
    }
    return 'authenticated';
  }

  /**
   * Преобразует комбинацию ролей D7 в объединение списков company_ids и widget_ids.
   *
   * @param array<int, string> $d7Roles
   * @param array<string, int> $companyIdByCode
   *
   * @return array{company_ids: array<int, int>, widget_ids: array<int, string>}
   */
  public function mapLegacyRolesToWhitelist(array $d7Roles, array $companyIdByCode): array {
    $companyCodes = [];
    $widgetIds = [];

    $widgetsBySections = function (array $sections): array {
      $ids = [];
      foreach ($this->widgetRegistry->getAll() as $wid => $widget) {
        if (in_array($widget['section'], $sections, TRUE)) {
          $ids[] = $wid;
        }
      }
      return $ids;
    };

    $roleNames = array_values($d7Roles);
    foreach ($d7Roles as $rid => $name) {
      if ($name === 'group user' || $rid === 14) {
        $companyCodes[] = 'gk';
        array_push($widgetIds, ...$widgetsBySections(['overview', 'investments', 'sales', 'debt', 'finance', 'production', 'inventory', 'hr']));
      }
      elseif ($name === 'trade_house user' || $rid === 4) {
        // Торговый Дом: строго без направления Joy Premium (jp).
        $companyCodes[] = 'td';
        array_push($widgetIds, ...$widgetsBySections(['overview', 'sales', 'debt', 'finance', 'production', 'inventory', 'procurement', 'registrations']));
      }
      elseif ($name === 'agrohimikat user' || $rid === 5) {
        $companyCodes[] = 'ah';
        array_push($widgetIds, ...$widgetsBySections(['overview', 'investments', 'sales', 'debt', 'finance', 'production', 'inventory', 'hr']));
      }
      elseif ($name === 'lubricants user' || $rid === 10) {
        $companyCodes[] = 'lb';
        array_push($widgetIds, ...$widgetsBySections(['overview', 'sales', 'debt', 'finance', 'production', 'inventory']));
      }
      elseif ($name === 'eva user' || $rid === 11) {
        $companyCodes[] = 'ev';
        array_push($widgetIds, ...$widgetsBySections(['overview', 'sales', 'debt', 'finance', 'production', 'inventory']));
      }
      elseif ($name === 'strada user' || $rid === 12) {
        // Joy Premium является направлением ООО «СТРАДА», поэтому оба контекста открываются strada user.
        $companyCodes[] = 'st';
        $companyCodes[] = 'jp';
        array_push($widgetIds, ...$widgetsBySections(['overview', 'sales', 'debt', 'finance', 'production', 'inventory']));
      }
      elseif ($name === 'smola user' || $rid === 13) {
        $companyCodes[] = 'sm';
        array_push($widgetIds, ...$widgetsBySections(['overview', 'sales', 'debt', 'finance', 'production', 'inventory']));
      }
      elseif ($name === 'finance_user' || $rid === 8) {
        $companyCodes[] = 'gk';
        $widgetIds[] = 'bank.daily_balances';
      }
      elseif ($name === 'dep_2vg user' || $rid === 7) {
        $companyCodes[] = 'td';
        array_push(
          $widgetIds,
          'overview.kpi_summary',
          'overview.favorites',
          'sales.ship_yoy',
          'sales.ship_plan_fact',
          'sales.revenue_structure',
          'sales.unpaid_deals'
        );
      }
      elseif ($name === 'dep_7 user' || $rid === 6) {
        $companyCodes[] = 'td';
        $widgetIds[] = 'registrations.registry';
        $widgetIds[] = 'finance.reg_expenses';
      }
      elseif ($name === 'dep_2a user' || $rid === 9 || in_array('dep_2a user', $roleNames, TRUE)) {
        // Для чистого dep_2a user BI-компании и виджеты не добавляются; доступ к трекеру будет по legacy_d7_roles.
      }
    }

    $companyIds = [];
    foreach (array_unique($companyCodes) as $code) {
      if (isset($companyIdByCode[$code])) {
        $companyIds[] = $companyIdByCode[$code];
      }
    }

    return [
      'company_ids' => array_values(array_unique($companyIds)),
      'widget_ids' => array_values(array_unique($widgetIds)),
    ];
  }

}
