<?php

declare(strict_types=1);

namespace Drupal\puls_core\Section;

/**
 * Реестр построителей разделов дашборда (Service Collector).
 */
final class SectionBuilderManager {

  /**
   * Зарегистрированные построители разделов, индексированные по section_id.
   *
   * @var array<string, \Drupal\puls_core\Section\SectionBuilderInterface>
   */
  private array $builders = [];

  /**
   * Регистрирует построитель раздела из контейнера служб.
   */
  public function addBuilder(SectionBuilderInterface $builder): void {
    $this->builders[$builder->getSectionId()] = $builder;
  }

  /**
   * Проверяет наличие специализированного построителя для раздела.
   */
  public function hasBuilder(string $section_id): bool {
    return isset($this->builders[$section_id]);
  }

  /**
   * Возвращает построитель раздела или NULL, если раздел ещё в разработке.
   */
  public function getBuilder(string $section_id): ?SectionBuilderInterface {
    return $this->builders[$section_id] ?? NULL;
  }

}
