<?php

declare(strict_types=1);

namespace Drupal\puls_widgets\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Хуки модуля puls_widgets (регистрация шаблона карточки, CSRF и глобальных модальных окон).
 */
class PulsWidgetsHooks {

  /**
   * Регистрирует тему шаблона карточки виджета.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'puls_widget_card' => [
        'variables' => [
          'widget_id' => '',
          'title' => '',
          'subtitle' => NULL,
          'badge' => NULL,
          'data_source' => NULL,
          'company_id' => 0,
          'period_date' => '',
          'year' => 0,
          'month' => 0,
          'chart_id' => '',
          'chart_config_json' => '',
          'chart_height' => '320px',
          'table' => NULL,
          'summary_strip' => NULL,
          'has_chart' => FALSE,
          'has_table' => FALSE,
          'default_mode' => 'chart',
          'allow_mode_switch' => TRUE,
          'is_favorite' => FALSE,
          'can_edit' => FALSE,
          'has_manual' => FALSE,
          'note_html' => '',
          'note_updated' => '',
          'note_author' => '',
          'export_xlsx_url' => NULL,
          'export_png' => FALSE,
          'col_span' => 1,
          'lineage_button' => NULL,
        ],
      ],
      'puls_widget_dialogs' => [
        'variables' => [],
      ],
    ];
  }

  /**
   * Передаёт CSRF-токен клиентским скриптам виджетов для авторизованных пользователей.
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    if (\Drupal::currentUser()->isAuthenticated()) {
      $attachments['#attached']['drupalSettings']['pulsWidgets'] = [
        'csrfToken' => \Drupal::csrfToken()->get('puls_widgets'),
      ];
      $attachments['#cache']['contexts'][] = 'user';
      $attachments['#cache']['contexts'][] = 'session';
    }
  }

  /**
   * Добавляет общие модальные диалоги примечаний и табличного ввода из Excel на страницу.
   */
  #[Hook('page_bottom')]
  public function pageBottom(array &$page_bottom): void {
    if (\Drupal::currentUser()->isAnonymous()) {
      return;
    }

    $page_bottom['puls_widgets_dialogs'] = [
      '#theme' => 'puls_widget_dialogs',
      '#attached' => [
        'library' => [
          'base11/native-dialog',
          'puls_widgets/widgets',
        ],
      ],
    ];
  }

}
