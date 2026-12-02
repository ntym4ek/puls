<?php

declare(strict_types=1);

namespace Drupal\puls_core\Registry;

use Drupal\Core\Extension\ModuleHandlerInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: реестр бизнес-секций портала">
// Назначение: единая точка регистрации доменных разделов (/d/{section}) и группировок
// сайдбара. Новые разделы в будущем добавляются через hook_puls_sections_alter().
//</editor-fold>

/**
 * Реестр аналитических и операционных секций портала Puls.
 */
final class SectionRegistry {

  /**
   * Внутризапросный кэш списка секций.
   *
   * @var array<string, array<string, mixed>>|null
   */
  private ?array $sectionsCache = NULL;

  public function __construct(
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Возвращает упорядоченный список доменных групп левого сайдбара.
   *
   * @return array<string, array<string, mixed>>
   */
  public function getGroups(): array {
    return [
      'management' => ['id' => 'management', 'label' => 'Управление', 'weight' => 10],
      'commerce' => ['id' => 'commerce', 'label' => 'Коммерция', 'weight' => 20],
      'finance' => ['id' => 'finance', 'label' => 'Финансы', 'weight' => 30],
      'operations' => ['id' => 'operations', 'label' => 'Операции и поставки', 'weight' => 40],
      'hr' => ['id' => 'hr', 'label' => 'Персонал', 'weight' => 50],
    ];
  }

  /**
   * Возвращает все зарегистрированные секции портала, отсортированные по weight.
   *
   * @return array<string, array<string, mixed>>
   */
  public function getAll(): array {
    if ($this->sectionsCache === NULL) {
      $sections = [
        'overview' => [
          'id' => 'overview',
          'title' => 'Сводка',
          'description' => 'Главные KPI и сводные итоги работы за выбранный период.',
          'group' => 'management',
          'icon' => 'bar-chart',
          'weight' => 10,
        ],
        'investments' => [
          'id' => 'investments',
          'title' => 'Инвестиции',
          'description' => 'Инвестиционная программа и план-факт исполнения бюджета капвложений.',
          'group' => 'management',
          'icon' => 'arrow-up',
          'weight' => 20,
        ],
        'sales' => [
          'id' => 'sales',
          'title' => 'Продажи и маржа',
          'description' => 'Отгрузки ERP и Бухгалтерии, выполнение планов сезона, контракты и наценка.',
          'group' => 'commerce',
          'icon' => 'cart',
          'weight' => 30,
        ],
        'debt' => [
          'id' => 'debt',
          'title' => 'Задолженность',
          'description' => 'Динамика ДЗ/КЗ, кредиты и детальный реестр долгов по договорам и УПД.',
          'group' => 'commerce',
          'icon' => 'warning',
          'weight' => 40,
        ],
        'finance' => [
          'id' => 'finance',
          'title' => 'Деньги и бюджеты',
          'description' => 'Поступления ДС год к году, исполнение БДДС и БДР.',
          'group' => 'finance',
          'icon' => 'bar-chart',
          'weight' => 50,
        ],
        'bank' => [
          'id' => 'bank',
          'title' => 'Банковские выписки',
          'description' => 'Ежедневные остатки по кассам, расчётным счетам и депозитам.',
          'group' => 'finance',
          'icon' => 'inbox',
          'weight' => 60,
        ],
        'production' => [
          'id' => 'production',
          'title' => 'Производство',
          'description' => 'План-факт выпуска продукции, посуточная статистика цехов и заказчики.',
          'group' => 'operations',
          'icon' => 'refresh',
          'weight' => 70,
        ],
        'inventory' => [
          'id' => 'inventory',
          'title' => 'Склад и запасы',
          'description' => 'Остатки сырья и готовой продукции, контроль критических сроков годности.',
          'group' => 'operations',
          'icon' => 'inbox',
          'weight' => 80,
        ],
        'procurement' => [
          'id' => 'procurement',
          'title' => 'Закупки и ВЭД',
          'description' => 'Цены производителей в Китае, логистика, пошлины и курсы валют.',
          'group' => 'operations',
          'icon' => 'external-link',
          'weight' => 90,
        ],
        'registrations' => [
          'id' => 'registrations',
          'title' => 'Регистрации СЗР',
          'description' => 'Реестр свидетельств государственной регистрации пестицидов и культур.',
          'group' => 'operations',
          'icon' => 'check',
          'weight' => 100,
        ],
        'hr' => [
          'id' => 'hr',
          'title' => 'Персонал и процессы',
          'description' => 'Численность персонала, динамика штата, подбор и документооборот.',
          'group' => 'hr',
          'icon' => 'user',
          'weight' => 110,
        ],
      ];

      $this->moduleHandler->alter('puls_sections', $sections);
      uasort($sections, static fn(array $a, array $b): int => ($a['weight'] ?? 0) <=> ($b['weight'] ?? 0));
      $this->sectionsCache = $sections;
    }

    return $this->sectionsCache;
  }

  /**
   * Возвращает определение секции по ID.
   */
  public function get(string $section_id): ?array {
    $all = $this->getAll();
    return $all[$section_id] ?? NULL;
  }

}
