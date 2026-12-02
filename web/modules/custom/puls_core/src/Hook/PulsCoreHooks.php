<?php

declare(strict_types=1);

namespace Drupal\puls_core\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

//<editor-fold defaultstate="collapsed" desc="Описание: ООП-хуки модуля puls_core">
// Назначение: адаптирует форму входа Drupal 11 для авторизации как по имени пользователя,
// так и по E-Mail (аналог ext_user из Drupal 7), и управляет видимостью вкладок в профиле.
//</editor-fold>

/**
 * ООП-реализации хуков ядра модуля puls_core (стандарт Drupal 11.4+).
 */
class PulsCoreHooks {

  use StringTranslationTrait;

  /**
   * Регистрирует Twig-шаблон страницы администрирования справочников.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'puls_dictionary_admin' => [
        'variables' => [
          'vocab' => '',
          'def' => [],
          'tabs' => [],
          'stats' => [],
          'filters' => [],
          'options' => [],
          'has_active_filters' => FALSE,
          'view_mode' => 'flat',
          'is_tree' => FALSE,
          'tree_max_depth' => 0,
          'columns' => [],
          'rows' => [],
          'pager' => NULL,
          'range_info' => [],
          'add_url' => '',
          'reset_url' => '',
          'tree_url' => '',
          'flat_url' => '',
          'base_url' => '',
          'sort' => '',
          'dir' => 'asc',
        ],
      ],
    ];
  }

  /**
   * Реализует hook_form_FORM_ID_alter() для формы входа user_login_form.
   *
   * Разрешает вход по E-Mail или логину пользователя.
   */
  #[Hook('form_user_login_form_alter')]
  public function formUserLoginAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    $form['name']['#title'] = $this->t('E-Mail или логин');
    $form['name']['#description'] = '';
    array_unshift($form['#validate'], [self::class, 'validateLoginByEmailOrName']);
  }

  /**
   * Подставляет системное имя пользователя, если в форму входа введён его E-Mail.
   */
  public static function validateLoginByEmailOrName(array &$form, FormStateInterface $form_state): void {
    $login = trim((string) $form_state->getValue('name'));
    if ($login === '' || !str_contains($login, '@')) {
      return;
    }

    $users = \Drupal::entityTypeManager()
      ->getStorage('user')
      ->loadByProperties(['mail' => $login]);

    if ($users) {
      $account = reset($users);
      $form_state->setValue('name', $account->getAccountName());
    }
  }

}
