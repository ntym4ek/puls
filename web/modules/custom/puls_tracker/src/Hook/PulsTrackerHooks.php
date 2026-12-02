<?php

declare(strict_types=1);

namespace Drupal\puls_tracker\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Хуки модуля puls_tracker (шаблоны администрирования и статистики переходов).
 */
class PulsTrackerHooks {

  /**
   * Регистрирует Twig-шаблоны реестра ссылок и детальной статистики QR-трекера.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'puls_tracker_admin' => [
        'variables' => [
          'links' => [],
          'stats' => [],
          'search' => '',
          'add_url' => '',
          'base_tracker_url' => '',
        ],
      ],
      'puls_tracker_stats' => [
        'variables' => [
          'link' => [],
          'stats' => [],
          'chart_config_json' => '',
          'short_url' => '',
          'qr_url' => '',
          'export_url' => '',
          'back_url' => '',
          'edit_url' => '',
        ],
      ],
    ];
  }

}
