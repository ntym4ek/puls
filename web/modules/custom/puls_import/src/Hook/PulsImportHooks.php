<?php

declare(strict_types=1);

namespace Drupal\puls_import\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Хуки модуля puls_import (автозапуск по cron и тема админ-дашборда импорта).
 */
class PulsImportHooks {

  /**
   * Запускает конвейер 1С-импорта по расписанию cron, если автоимпорт включён.
   */
  #[Hook('cron')]
  public function cron(): void {
    $config = \Drupal::config('puls_import.settings');
    if (!$config->get('enabled')) {
      return;
    }

    /** @var \Drupal\puls_import\Service\ImportPipelineService $pipeline */
    $pipeline = \Drupal::service('puls_import.pipeline');
    $pipeline->run();
  }

  /**
   * Регистрирует Twig-шаблон страницы администрирования 1С-импорта.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'puls_import_admin' => [
        'variables' => [
          'stats' => [],
          'settings_form' => NULL,
          'upload_form' => NULL,
          'run_url' => '',
          'run_csrf_token' => '',
          'prune_url' => '',
          'prune_csrf_token' => '',
          'api_info' => [],
          'sla_rows' => [],
          'quarantine_rows' => [],
          'streams' => [],
          'logs' => [],
          'filter_status' => '',
          'filter_stream' => '',
          'filter_protocol' => '',
        ],
      ],
    ];
  }

}
