<?php

declare(strict_types=1);

namespace Drupal\puls_lineage\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\puls_core\Access\PulsAccessManager;

//<editor-fold defaultstate="collapsed" desc="Описание: интеграция UI инспектора в карточки виджетов и KPI-полосы">
// Назначение:
// 1) hook_theme(): регистрирует шаблоны кнопки-триггера и глобального диалога инспекции;
// 2) hook_preprocess_puls_widget_card(): автоматически добавляет кнопку «Источники данных»
//    во все карточки WidgetCardBuilder строго для администраторов;
// 3) hook_puls_section_build_alter(): автоматически оборачивает KPI-полосы (#puls_widget_id)
//    административной шапкой с кнопкой «Источники KPI»;
// 4) hook_page_bottom(): подключает диалог диагностики и JS-библиотеку только администраторам.
//</editor-fold>

/**
 * Хуки модуля puls_lineage для автоматического встраивания UI администратора.
 */
class PulsLineageHooks {

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * Регистрирует шаблоны кнопки инспектора и диалогового окна.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'puls_lineage_trigger' => [
        'variables' => [
          'widget_id' => '',
          'widget_title' => '',
          'company_id' => 0,
          'year' => 0,
          'month' => 0,
          'variant' => 'card',
          'label' => 'Источники',
        ],
      ],
      'puls_lineage_dialog' => [
        'variables' => [],
      ],
    ];
  }

  /**
   * Автоматически добавляет кнопку инспектора в каждую карточку BI-виджета для админа.
   */
  #[Hook('preprocess_puls_widget_card')]
  public function preprocessPulsWidgetCard(array &$variables): void {
    if (!$this->accessManager->isAdmin($this->currentUser->getAccount())) {
      return;
    }

    $widget_id = (string) ($variables['widget_id'] ?? '');
    if ($widget_id === '') {
      return;
    }

    $variables['lineage_button'] = [
      '#theme' => 'puls_lineage_trigger',
      '#widget_id' => $widget_id,
      '#widget_title' => (string) ($variables['title'] ?? ''),
      '#company_id' => (int) ($variables['company_id'] ?? 0),
      '#year' => (int) ($variables['year'] ?? 0),
      '#month' => (int) ($variables['month'] ?? 0),
      '#variant' => 'card',
      '#label' => 'Источники',
      '#attached' => [
        'library' => ['puls_lineage/inspector'],
      ],
    ];
  }

  /**
   * Оборачивает KPI-полосу секции в блок с кнопкой инспектора источников (только для админа).
   *
   * @param array<string, mixed> $build
   * @param array<string, mixed> $context
   */
  #[Hook('puls_section_build_alter')]
  public function pulsSectionBuildAlter(array &$build, array $context): void {
    if (!$this->accessManager->isAdmin($this->currentUser->getAccount())) {
      return;
    }

    if (empty($build['kpis']) || !is_array($build['kpis'])) {
      return;
    }

    $widget_id = (string) ($build['kpis']['#puls_widget_id'] ?? '');
    if ($widget_id === '') {
      return;
    }

    $company = $context['company'] ?? NULL;
    $period = $context['period'] ?? [];
    $widget_title = (string) ($build['kpis']['#puls_widget_title'] ?? 'KPI-показатели раздела');

    $kpis_render = $build['kpis'];
    unset($kpis_render['#puls_widget_id'], $kpis_render['#puls_widget_title']);

    $build['kpis'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['puls-kpi-block']],
      '#attached' => [
        'library' => ['puls_lineage/inspector'],
      ],
      'admin_bar' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['puls-kpi-block__bar']],
        'trigger' => [
          '#theme' => 'puls_lineage_trigger',
          '#widget_id' => $widget_id,
          '#widget_title' => $widget_title,
          '#company_id' => $company ? (int) $company->id : 0,
          '#year' => (int) ($period['year'] ?? 0),
          '#month' => (int) ($period['month'] ?? 0),
          '#variant' => 'kpi',
          '#label' => 'Источники KPI',
        ],
      ],
      'strip' => $kpis_render,
    ];
  }

  /**
   * Добавляет модальное окно инспектора Data Lineage на страницу только администраторам.
   */
  #[Hook('page_bottom')]
  public function pageBottom(array &$page_bottom): void {
    if (!$this->accessManager->isAdmin($this->currentUser->getAccount())) {
      return;
    }

    $page_bottom['puls_lineage_dialog'] = [
      '#theme' => 'puls_lineage_dialog',
      '#attached' => [
        'library' => [
          'base11/native-dialog',
          'puls_lineage/inspector',
        ],
      ],
      '#cache' => [
        'contexts' => ['user'],
      ],
    ];
  }

}
