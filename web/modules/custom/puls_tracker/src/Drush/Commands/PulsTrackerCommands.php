<?php

declare(strict_types=1);

namespace Drupal\puls_tracker\Drush\Commands;

use Drupal\puls_tracker\Service\TrackerMigrator;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Psr\Container\ContainerInterface;

/**
 * Drush-команда переноса QR/URL-ссылок трекера из Drupal 7.
 */
final class PulsTrackerCommands extends DrushCommands {

  public function __construct(
    private readonly TrackerMigrator $migrator,
  ) {
    parent::__construct();
  }

  public static function create(ContainerInterface $container): self {
    return new self($container->get('puls_tracker.migrator'));
  }

  /**
   * Мигрирует ссылки eck_tracker_link из БД Drupal 7 с сохранением ID.
   */
  #[CLI\Command(name: 'puls:migrate-tracker', aliases: ['pmig-tr'])]
  public function migrateTracker(): int {
    $res = $this->migrator->migrate();
    $this->io()->success(sprintf(
      'Трекер мигрирован: ссылок %d, переходов %d (оригинальные ID сохранены).',
      $res['links'],
      $res['clicks']
    ));
    return self::EXIT_SUCCESS;
  }

}
