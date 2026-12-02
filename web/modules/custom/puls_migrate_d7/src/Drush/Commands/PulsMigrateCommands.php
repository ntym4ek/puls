<?php

declare(strict_types=1);

namespace Drupal\puls_migrate_d7\Drush\Commands;

use Drupal\Core\Database\Connection;
use Drupal\puls_migrate_d7\Service\LegacyConnectionFactory;
use Drupal\puls_migrate_d7\Service\MigrationRunner;
use Drupal\puls_migrate_d7\Service\MigrationVerifier;
use Drupal\puls_migrate_d7\Service\SqlDumpImporter;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Psr\Container\ContainerInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: Drush-команды миграции, импорта дампов и сверки сумм">
// Назначение: предоставляет CLI-команды для полного или частичного переноса данных D7,
// развёртывания продакшен-бэкапа (.sql/.sql.gz) в отдельную БД и математической сверки сумм.
//</editor-fold>

/**
 * Drush-команды модуля puls_migrate_d7.
 */
final class PulsMigrateCommands extends DrushCommands {

  public function __construct(
    private readonly LegacyConnectionFactory $connectionFactory,
    private readonly SqlDumpImporter $dumpImporter,
    private readonly MigrationRunner $runner,
    private readonly MigrationVerifier $verifier,
  ) {
    parent::__construct();
  }

  /**
   * Фабрика создания команды из контейнера Drupal (Drush 13).
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_migrate_d7.connection_factory'),
      $container->get('puls_migrate_d7.dump_importer'),
      $container->get('puls_migrate_d7.runner'),
      $container->get('puls_migrate_d7.verifier'),
    );
  }

  /**
   * Выполняет полную или частичную миграцию данных из БД Drupal 7 в Puls.
   */
  #[CLI\Command(name: 'puls:migrate', aliases: ['pmig'])]
  #[CLI\Option(name: 'source', description: 'Ключ подключения к БД D7 в settings.php (по умолчанию legacy).')]
  #[CLI\Option(name: 'db-host', description: 'Хост MySQL БД D7 (переопределяет --source).')]
  #[CLI\Option(name: 'db-port', description: 'Порт MySQL БД D7.')]
  #[CLI\Option(name: 'db-name', description: 'Имя БД D7 (переопределяет --source).')]
  #[CLI\Option(name: 'db-user', description: 'Пользователь БД D7.')]
  #[CLI\Option(name: 'db-pass', description: 'Пароль БД D7.')]
  #[CLI\Option(name: 'only', description: 'Этапы: all, users, dictionaries, facts, registries (через запятую).')]
  #[CLI\Option(name: 'preserve-access', description: 'Не перезаписывать матрицу прав для уже существующих пользователей Puls.')]
  #[CLI\Option(name: 'overwrite-passwords', description: 'Принудительно перезаписать даже уже обновлённые $2y$-пароли.')]
  #[CLI\Usage(name: 'drush puls:migrate', description: 'Полная миграция из подключения legacy.')]
  #[CLI\Usage(name: 'drush puls:migrate --db-name=dash_prod --preserve-access', description: 'Обновление из развёрнутого боевого бэкапа с сохранением ручной настройки прав.')]
  public function migrate(array $options = [
    'source' => 'legacy',
    'db-host' => '',
    'db-port' => '',
    'db-name' => '',
    'db-user' => '',
    'db-pass' => '',
    'only' => 'all',
    'preserve-access' => FALSE,
    'overwrite-passwords' => FALSE,
  ]): int {
    $legacy = $this->resolveLegacyConnection($options);
    $info = $this->connectionFactory->inspectSource($legacy);
    if (!$info['ok']) {
      $this->io()->error('Не найдены обязательные таблицы D7: ' . implode(', ', $info['missing_tables']));
      return self::EXIT_FAILURE;
    }

    $this->io()->title(sprintf('Миграция Drupal 7 (%s@%s:%s) -> Puls', $info['database'], $info['host'], $info['port']));
    $result = $this->runner->run($legacy, [
      'only' => (string) $options['only'],
      'preserve_access' => !empty($options['preserve-access']),
      'overwrite_passwords' => !empty($options['overwrite-passwords']),
    ]);

    $this->renderMigrationSummary($result);
    return self::EXIT_SUCCESS;
  }

  /**
   * Сверяет количество строк и контрольные суммы между БД Drupal 7 и Puls.
   */
  #[CLI\Command(name: 'puls:migrate-verify', aliases: ['pmig-v'])]
  #[CLI\Option(name: 'source', description: 'Ключ подключения к БД D7 в settings.php (по умолчанию legacy).')]
  #[CLI\Option(name: 'db-host', description: 'Хост MySQL БД D7.')]
  #[CLI\Option(name: 'db-port', description: 'Порт MySQL БД D7.')]
  #[CLI\Option(name: 'db-name', description: 'Имя БД D7.')]
  #[CLI\Option(name: 'db-user', description: 'Пользователь БД D7.')]
  #[CLI\Option(name: 'db-pass', description: 'Пароль БД D7.')]
  #[CLI\Usage(name: 'drush puls:migrate-verify', description: 'Запускает сверку БД dash -> puls.')]
  public function verify(array $options = [
    'source' => 'legacy',
    'db-host' => '',
    'db-port' => '',
    'db-name' => '',
    'db-user' => '',
    'db-pass' => '',
  ]): int {
    $legacy = $this->resolveLegacyConnection($options);
    $report = $this->verifier->verify($legacy);

    $this->io()->title('Автоматическая сверка контрольных сумм Drupal 7 vs Puls');
    $rows = [];
    foreach ($report['checks'] as $item) {
      $rows[] = [
        $item['category'],
        $item['check'],
        $item['d7_value'],
        $item['d11_value'],
        $item['diff'],
        $item['passed'] ? '<info>OK</info>' : '<error>ОШИБКА</error>',
      ];
    }

    $this->io()->table(['Блок', 'Проверка', 'D7 (dash)', 'D11 (puls)', 'Разница', 'Статус'], $rows);

    if ($report['all_passed']) {
      $this->io()->success(sprintf(
        'Все %d проверок пройдены успешно (расхождений: 0).',
        $report['passed_count']
      ));
      return self::EXIT_SUCCESS;
    }

    $this->io()->error(sprintf(
      'Обнаружены расхождения: %d ошибок из %d проверок.',
      $report['failed_count'],
      $report['passed_count'] + $report['failed_count']
    ));
    return self::EXIT_FAILURE;
  }

  /**
   * Загружает SQL-дамп боевой БД D7 (.sql/.sql.gz), выполняет миграцию и сверку сумм.
   */
  #[CLI\Command(name: 'puls:import-d7-dump', aliases: ['pmig-dump'])]
  #[CLI\Argument(name: 'dumpPath', description: 'Абсолютный путь к файлу дампа (.sql или .sql.gz).')]
  #[CLI\Option(name: 'db-host', description: 'Хост MySQL для развёртывания дампа (по умолчанию 127.127.126.5).')]
  #[CLI\Option(name: 'db-port', description: 'Порт MySQL (по умолчанию 3306).')]
  #[CLI\Option(name: 'db-name', description: 'Целевое имя временной/промежуточной БД (по умолчанию dash_prod).')]
  #[CLI\Option(name: 'db-user', description: 'Пользователь MySQL.')]
  #[CLI\Option(name: 'db-pass', description: 'Пароль MySQL.')]
  #[CLI\Option(name: 'preserve-access', description: 'Сохранить уже настроенные в Puls права доступа сотрудников.')]
  #[CLI\Usage(name: 'drush puls:import-d7-dump C:/backups/dash_prod.sql.gz --preserve-access', description: 'Разворачивает продакшен-бэкап в dash_prod, переносит данные в Puls и сверяет суммы.')]
  public function importDump(string $dumpPath, array $options = [
    'db-host' => '127.127.126.5',
    'db-port' => '3306',
    'db-name' => 'dash_prod',
    'db-user' => 'root',
    'db-pass' => '',
    'preserve-access' => FALSE,
  ]): int {
    $this->io()->title('Импорт SQL-дампа продакшена Drupal 7 и обновление Puls');
    $this->io()->text(sprintf('Загрузка файла "%s" в БД %s (%s:%s)...', $dumpPath, $options['db-name'], $options['db-host'], $options['db-port']));

    $dumpResult = $this->dumpImporter->importDumpToDatabase(
      $dumpPath,
      (string) $options['db-host'],
      (int) $options['db-port'],
      (string) $options['db-name'],
      (string) $options['db-user'],
      (string) $options['db-pass'],
      TRUE
    );

    $this->io()->success(sprintf(
      'Дамп развёрнут за %s сек (метод: %s). Запуск переноса в Puls...',
      $dumpResult['elapsed_sec'],
      $dumpResult['method']
    ));

    $legacy = $this->connectionFactory->getConnection('legacy', [
      'host' => $dumpResult['host'],
      'port' => $dumpResult['port'],
      'database' => $dumpResult['database'],
      'username' => $dumpResult['username'],
      'password' => $dumpResult['password'],
    ]);

    $migResult = $this->runner->run($legacy, [
      'only' => 'all',
      'preserve_access' => !empty($options['preserve-access']),
    ]);
    $this->renderMigrationSummary($migResult);

    return $this->verify([
      'source' => 'legacy',
      'db-host' => $dumpResult['host'],
      'db-port' => $dumpResult['port'],
      'db-name' => $dumpResult['database'],
      'db-user' => $dumpResult['username'],
      'db-pass' => $dumpResult['password'],
    ]);
  }

  /**
   * Разрешает подключение к источнику из опций CLI.
   *
   * @param array<string, mixed> $options
   */
  private function resolveLegacyConnection(array $options): Connection {
    $override = [];
    foreach (['db-host' => 'host', 'db-port' => 'port', 'db-name' => 'database', 'db-user' => 'username', 'db-pass' => 'password'] as $opt => $key) {
      if (isset($options[$opt]) && (string) $options[$opt] !== '') {
        $override[$key] = (string) $options[$opt];
      }
    }
    return $this->connectionFactory->getConnection((string) ($options['source'] ?? 'legacy'), $override);
  }

  /**
   * Выводит сводную таблицу результатов миграции.
   *
   * @param array<string, mixed> $result
   */
  private function renderMigrationSummary(array $result): void {
    $rows = [];
    if (!empty($result['users'])) {
      $u = $result['users'];
      $rows[] = ['Пользователи', sprintf(
        'создано: %d, обновлено: %d, пропущено blocked: %d, пароли: %d, права: %d (сохранено: %d)',
        $u['created'], $u['updated'], $u['skipped_blocked'], $u['passwords_written'], $u['access_synced'], $u['access_preserved']
      ), $u['elapsed_sec'] . ' с'];
    }
    if (!empty($result['dictionaries'])) {
      $parts = [];
      foreach ($result['dictionaries']['counts'] as $k => $v) {
        $parts[] = "$k=$v";
      }
      $rows[] = ['Справочники', implode(', ', $parts), $result['dictionaries']['elapsed_sec'] . ' с'];
    }
    if (!empty($result['facts'])) {
      $parts = [];
      foreach ($result['facts']['counts'] as $k => $v) {
        $parts[] = "$k=$v";
      }
      $rows[] = ['Витрины фактов', implode(', ', $parts), $result['facts']['elapsed_sec'] . ' с'];
    }
    if (!empty($result['registries'])) {
      $parts = [];
      foreach ($result['registries']['counts'] as $k => $v) {
        $parts[] = "$k=$v";
      }
      $rows[] = ['Реестры', implode(', ', $parts), $result['registries']['elapsed_sec'] . ' с'];
    }

    $this->io()->table(['Этап', 'Детализация', 'Время'], $rows);
    if (!empty($result['users']['uid1_email_collision'])) {
      $this->io()->warning($result['users']['uid1_email_collision']);
    }
    $this->io()->text('Общее время миграции: ' . $result['elapsed_sec'] . ' сек.');
  }

}
