<?php

declare(strict_types=1);

namespace Drupal\puls_import\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Site\Settings;

/**
 * Форма конфигурации автоимпорта 1С (v1), HTTP Push API v2 и опроса курсов ЦБ РФ.
 */
final class ImportSettingsForm extends ConfigFormBase {

  public function getFormId(): string {
    return 'puls_import_settings_form';
  }

  protected function getEditableConfigNames(): array {
    return ['puls_import.settings'];
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('puls_import.settings');

    $form['enabled'] = [
      '#type' => 'checkbox',
      '#title' => 'Включить автоматический импорт файлов v1 из 1С по cron',
      '#default_value' => (bool) $config->get('enabled'),
    ];

    $form['cbr_enabled'] = [
      '#type' => 'checkbox',
      '#title' => 'Разрешить онлайн-загрузку актуального курса CNY/USD с cbr.ru (с кэшем в БД)',
      '#default_value' => (bool) $config->get('cbr_enabled'),
    ];

    $form['exchange_uri'] = [
      '#type' => 'textfield',
      '#title' => 'Каталог обмена v1 с 1С (URI или путь)',
      '#default_value' => (string) ($config->get('exchange_uri') ?: 'private://exchange'),
      '#required' => TRUE,
    ];

    $form['batch_limit'] = [
      '#type' => 'number',
      '#title' => 'Лимит файлов v1 за один запуск cron',
      '#default_value' => (int) ($config->get('batch_limit') ?: 50),
      '#min' => 1,
      '#max' => 500,
      '#required' => TRUE,
    ];

    $form['min_file_age_sec'] = [
      '#type' => 'number',
      '#title' => 'Минимальный возраст файла перед захватом (сек)',
      '#description' => 'Защита от гонки записи: слишком свежие файлы будут взяты на следующем цикле cron.',
      '#default_value' => (int) ($config->get('min_file_age_sec') ?? 3),
      '#min' => 0,
      '#max' => 300,
      '#required' => TRUE,
    ];

    $form['archive_retention_days'] = [
      '#type' => 'number',
      '#title' => 'Срок хранения архивов success/ и fail/ (дней)',
      '#default_value' => (int) ($config->get('archive_retention_days') ?? 90),
      '#min' => 7,
      '#max' => 3650,
      '#required' => TRUE,
    ];

    $form['api_v2'] = [
      '#type' => 'details',
      '#title' => 'Настройки HTTP Push API v2 (/api/v2/ingest/*)',
      '#open' => TRUE,
    ];

    $form['api_v2']['api_v2_enabled'] = [
      '#type' => 'checkbox',
      '#title' => 'Включить приём выгрузок по HTTP Push API v2',
      '#default_value' => (bool) ($config->get('api_v2_enabled') ?? TRUE),
    ];

    $hasSettingsSecret = trim((string) Settings::get('puls_ingest_secret', '')) !== '';
    $form['api_v2']['api_secret'] = [
      '#type' => 'textfield',
      '#title' => 'Секрет HMAC / Bearer-токен для 1С',
      '#description' => $hasSettingsSecret
        ? 'В settings.php уже задан puls_ingest_secret — он имеет приоритет над этим полем.'
        : 'Рекомендуется задать в settings.php ($settings[\'puls_ingest_secret\']), но можно указать и здесь для теста.',
      '#default_value' => (string) ($config->get('api_secret') ?? ''),
      '#maxlength' => 255,
    ];

    $form['api_v2']['api_allowed_ips'] = [
      '#type' => 'textarea',
      '#title' => 'Белый список IP / CIDR серверов 1С (необязательно)',
      '#description' => 'Через запятую или с новой строки, например: 192.168.10.15, 10.0.0.0/24. Оставьте пустым, чтобы разрешить с любого IP при верной подписи.',
      '#default_value' => (string) ($config->get('api_allowed_ips') ?? ''),
      '#rows' => 2,
    ];

    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('puls_import.settings')
      ->set('enabled', (bool) $form_state->getValue('enabled'))
      ->set('cbr_enabled', (bool) $form_state->getValue('cbr_enabled'))
      ->set('exchange_uri', rtrim(trim((string) $form_state->getValue('exchange_uri')), '/'))
      ->set('batch_limit', max(1, (int) $form_state->getValue('batch_limit')))
      ->set('min_file_age_sec', max(0, (int) $form_state->getValue('min_file_age_sec')))
      ->set('archive_retention_days', max(7, (int) $form_state->getValue('archive_retention_days')))
      ->set('api_v2_enabled', (bool) $form_state->getValue('api_v2_enabled'))
      ->set('api_secret', trim((string) $form_state->getValue('api_secret')))
      ->set('api_allowed_ips', trim((string) $form_state->getValue('api_allowed_ips')))
      ->save();

    parent::submitForm($form, $form_state);
  }

}
