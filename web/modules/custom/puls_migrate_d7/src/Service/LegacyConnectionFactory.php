<?php

declare(strict_types=1);

namespace Drupal\puls_migrate_d7\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;

//<editor-fold defaultstate="collapsed" desc="Описание: фабрика подключения к локальной и боевой БД Drupal 7">
// Назначение: централизует получение объекта Connection для исходной БД Drupal 7 —
// как из настроек settings.local.php ('legacy'), так и по произвольным параметрам
// (например, при подключении базы, развёрнутой из продакшен-бэкапа).
//</editor-fold>

/**
 * Фабрика подключений и диагностики исходной базы данных Drupal 7.
 */
final class LegacyConnectionFactory {

  /**
   * Возвращает подключение к БД Drupal 7 (по ключу settings.php или через переопределение).
   *
   * @param string $key
   *   Имя ключа подключения в settings.php (по умолчанию 'legacy').
   * @param array<string, mixed> $override
   *   Необязательные параметры: database, host, port, username, password.
   */
  public function getConnection(string $key = 'legacy', array $override = []): Connection {
    $has_override = !empty($override['database']) || !empty($override['host']);
    if ($has_override) {
      $base_info = Database::getConnectionInfo($key)['default'] ?? [
        'driver' => 'mysql',
        'host' => '127.127.126.5',
        'port' => '3306',
        'username' => 'root',
        'password' => '',
        'database' => 'dash',
        'prefix' => '',
      ];
      $info = [
        'driver' => 'mysql',
        'namespace' => 'Drupal\\mysql\\Driver\\Database\\mysql',
        'autoload' => 'core/modules/mysql/src/Driver/Database/mysql/',
        'database' => (string) ($override['database'] ?? $base_info['database']),
        'username' => (string) ($override['username'] ?? $base_info['username']),
        'password' => (string) ($override['password'] ?? $base_info['password']),
        'host' => (string) ($override['host'] ?? $base_info['host']),
        'port' => (string) ($override['port'] ?? ($base_info['port'] ?? '3306')),
        'prefix' => (string) ($override['prefix'] ?? ''),
      ];
      Database::closeConnection('default', 'puls_legacy_custom');
      Database::addConnectionInfo('puls_legacy_custom', 'default', $info);
      return Database::getConnection('default', 'puls_legacy_custom');
    }

    if (Database::getConnectionInfo($key) === []) {
      throw new \RuntimeException(sprintf('Подключение БД "%s" не настроено в settings.php / settings.local.php.', $key));
    }

    return Database::getConnection('default', $key);
  }

  /**
   * Проверяет доступность таблиц Drupal 7 и возвращает сводную статистику источника.
   *
   * @return array<string, mixed>
   */
  public function inspectSource(Connection $legacy): array {
    $options = $legacy->getConnectionOptions();
    $schema = $legacy->schema();

    $required_tables = ['users', 'role', 'users_roles', 'taxonomy_vocabulary', 'taxonomy_term_data', 'eck_ship', 'eck_debt'];
    $missing = [];
    foreach ($required_tables as $table) {
      if (!$schema->tableExists($table)) {
        $missing[] = $table;
      }
    }

    $stats = [
      'database' => (string) ($options['database'] ?? ''),
      'host' => (string) ($options['host'] ?? ''),
      'port' => (string) ($options['port'] ?? '3306'),
      'ok' => $missing === [],
      'missing_tables' => $missing,
      'counts' => [],
    ];

    if (!$stats['ok']) {
      return $stats;
    }

    $stats['counts'] = [
      'users_active' => (int) $legacy->query('SELECT COUNT(*) FROM {users} WHERE uid > 1 AND status = 1')->fetchField(),
      'users_blocked' => (int) $legacy->query('SELECT COUNT(*) FROM {users} WHERE uid > 1 AND status = 0')->fetchField(),
      'terms' => (int) $legacy->query('SELECT COUNT(*) FROM {taxonomy_term_data}')->fetchField(),
      'eck_ship' => (int) $legacy->query('SELECT COUNT(*) FROM {eck_ship}')->fetchField(),
      'eck_plan' => $schema->tableExists('eck_plan') ? (int) $legacy->query('SELECT COUNT(*) FROM {eck_plan}')->fetchField() : 0,
      'eck_production' => $schema->tableExists('eck_production') ? (int) $legacy->query('SELECT COUNT(*) FROM {eck_production}')->fetchField() : 0,
      'eck_cash_income' => $schema->tableExists('eck_cash_income') ? (int) $legacy->query('SELECT COUNT(*) FROM {eck_cash_income}')->fetchField() : 0,
      'eck_cash_outcome' => $schema->tableExists('eck_cash_outcome') ? (int) $legacy->query('SELECT COUNT(*) FROM {eck_cash_outcome}')->fetchField() : 0,
      'eck_debt' => (int) $legacy->query('SELECT COUNT(*) FROM {eck_debt}')->fetchField(),
      'eck_debt_realization' => $schema->tableExists('eck_debt_realization') ? (int) $legacy->query('SELECT COUNT(*) FROM {eck_debt_realization}')->fetchField() : 0,
      'eck_bank_doc' => $schema->tableExists('eck_bank_doc') ? (int) $legacy->query('SELECT COUNT(*) FROM {eck_bank_doc}')->fetchField() : 0,
      'eck_remains' => $schema->tableExists('eck_remains') ? (int) $legacy->query('SELECT COUNT(*) FROM {eck_remains}')->fetchField() : 0,
      'eck_analog_price' => $schema->tableExists('eck_analog_price') ? (int) $legacy->query('SELECT COUNT(*) FROM {eck_analog_price}')->fetchField() : 0,
      'eck_registration' => $schema->tableExists('eck_registration') ? (int) $legacy->query('SELECT COUNT(*) FROM {eck_registration}')->fetchField() : 0,
    ];

    return $stats;
  }

}
