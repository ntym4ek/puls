<?php

declare(strict_types=1);

namespace Drupal\puls_migrate_d7\Service;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: координатор поэтапного переноса данных из Drupal 7">
// Назначение: запускает этапы миграции в строгом порядке зависимостей
// (пользователи -> справочники -> витрины фактов -> реестры) с возможностью частичного
// запуска и повторного безопасного обновления из продакшен-бэкапа.
//</editor-fold>

/**
 * Координатор выполнения миграции из Drupal 7 в Puls.
 */
final class MigrationRunner {

  public function __construct(
    private readonly UserMigrator $userMigrator,
    private readonly DictionaryMigrator $dictionaryMigrator,
    private readonly FactMigrator $factMigrator,
    private readonly RegistryMigrator $registryMigrator,
  ) {}

  /**
   * Запускает миграцию выбранных или всех этапов.
   *
   * @param \Drupal\Core\Database\Connection $legacy
   *   Подключение к исходной БД Drupal 7.
   * @param array<string, mixed> $options
   *   Поддерживаемые опции:
   *   - only: 'all' | 'users' | 'dictionaries' | 'facts' | 'registries' (или список через запятую);
   *   - preserve_access: bool (не перезаписывать матрицу прав уже существующих пользователей);
   *   - overwrite_passwords: bool (принудительно перезаписать даже обновлённые $2y$ пароли);
   *   - sync_blocked: bool (синхронизировать блокировку для ставших status=0 аккаунтов).
   *
   * @return array<string, mixed>
   */
  public function run(Connection $legacy, array $options = []): array {
    $started = microtime(TRUE);
    $stages = $this->parseStages((string) ($options['only'] ?? 'all'));
    $preserveAccess = !empty($options['preserve_access']);
    $overwritePasswords = !empty($options['overwrite_passwords']);
    $syncBlocked = array_key_exists('sync_blocked', $options) ? (bool) $options['sync_blocked'] : TRUE;

    $results = [
      'stages' => $stages,
      'users' => NULL,
      'dictionaries' => NULL,
      'facts' => NULL,
      'registries' => NULL,
      'elapsed_sec' => 0.0,
    ];

    if (in_array('users', $stages, TRUE)) {
      $results['users'] = $this->userMigrator->migrate(
        $legacy,
        $preserveAccess,
        $overwritePasswords,
        $syncBlocked
      );
    }

    $maps = NULL;
    if (in_array('dictionaries', $stages, TRUE)) {
      $dictResult = $this->dictionaryMigrator->migrate($legacy);
      $maps = $dictResult['maps'];
      unset($dictResult['maps']);
      $results['dictionaries'] = $dictResult;
    }

    $needsMaps = in_array('facts', $stages, TRUE) || in_array('registries', $stages, TRUE);
    if ($needsMaps && $maps === NULL) {
      $maps = $this->dictionaryMigrator->buildMapsFromStorage($legacy);
    }

    if (in_array('facts', $stages, TRUE) && $maps !== NULL) {
      $results['facts'] = $this->factMigrator->migrate($legacy, $maps);
    }

    if (in_array('registries', $stages, TRUE) && $maps !== NULL) {
      $results['registries'] = $this->registryMigrator->migrate($legacy, $maps);
    }

    $results['elapsed_sec'] = round(microtime(TRUE) - $started, 2);
    return $results;
  }

  /**
   * Разбирает фильтр этапов в упорядоченный список.
   *
   * @return array<int, string>
   */
  private function parseStages(string $only): array {
    $all = ['users', 'dictionaries', 'facts', 'registries'];
    $clean = strtolower(trim($only));
    if ($clean === '' || $clean === 'all') {
      return $all;
    }

    $requested = array_map('trim', explode(',', $clean));
    $ordered = [];
    foreach ($all as $stage) {
      if (in_array($stage, $requested, TRUE)) {
        $ordered[] = $stage;
      }
    }

    if ($ordered === []) {
      throw new \InvalidArgumentException(sprintf(
        'Неизвестный этап миграции "%s". Допустимые значения: all, users, dictionaries, facts, registries.',
        $only
      ));
    }

    return $ordered;
  }

}
