<?php

declare(strict_types=1);

namespace Drupal\puls_core\Section;

/**
 * Интерфейс построителя содержимого раздела аналитического портала.
 */
interface SectionBuilderInterface {

  /**
   * Возвращает машинный идентификатор раздела из SectionRegistry.
   */
  public function getSectionId(): string;

  /**
   * Формирует render-массив содержимого раздела дашборда.
   *
   * @param array $context
   *   Контекст построения раздела:
   *   - section: array (метаданные раздела из SectionRegistry);
   *   - company: object|null (выбранная компания из puls_company);
   *   - allowed_companies: array<object> (доступные пользователю компании);
   *   - period: array (активный отчётный период и границы сезона);
   *   - widgets: array<string, array> (разрешённые виджеты текущего раздела);
   *   - account: \Drupal\Core\Session\AccountInterface (текущий пользователь).
   *
   * @return array
   *   Render-массив Drupal.
   */
  public function build(array $context): array;

}
