<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\puls_operations\Screen\KioskTokenManager;
use Drupal\puls_operations\Screen\ScreenRegistry;
use Symfony\Component\DependencyInjection\ContainerInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: форма привязки ТВ-устройства по 6-значному PIN-коду">
// Назначение: размещается в каталоге /screens; связывает открытую на телевизоре страницу /tv
// с выбранным инфоэкраном компании и опциональным списком разрешённых IP-адресов.
//</editor-fold>

/**
 * Форма удалённой привязки ТВ по PIN-коду.
 */
final class ScreenPairForm extends FormBase {

  public function __construct(
    private readonly ScreenRegistry $screenRegistry,
    private readonly KioskTokenManager $tokenManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_operations.screen_registry'),
      $container->get('puls_operations.kiosk_token_manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'puls_operations_screen_pair_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $options = [];
    foreach ($this->screenRegistry->getAllowedForAccount($this->currentUser()) as $code => $screen) {
      $options[$code] = $screen['title'];
    }

    $form['pairing_code'] = [
      '#type' => 'textfield',
      '#title' => 'PIN-код с экрана телевизора (/tv)',
      '#placeholder' => 'Например: 482 195',
      '#maxlength' => 12,
      '#required' => TRUE,
    ];

    $form['screen_code'] = [
      '#type' => 'select',
      '#title' => 'Целевой инфоэкран',
      '#options' => $options,
      '#empty_option' => '— Выберите инфоэкран —',
      '#required' => TRUE,
    ];

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => 'Название места установки',
      '#placeholder' => 'Например: Цех №1, главный экран',
      '#maxlength' => 120,
    ];

    $form['allowed_ips'] = [
      '#type' => 'textfield',
      '#title' => 'Разрешённые IP / подсети (необязательно)',
      '#placeholder' => 'Например: 192.168.10.0/24',
      '#maxlength' => 255,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => 'Привязать ТВ по PIN',
      '#button_type' => 'primary',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $pin = preg_replace('/\D+/', '', (string) $form_state->getValue('pairing_code')) ?? '';
    if (strlen($pin) !== 6) {
      $form_state->setErrorByName('pairing_code', 'Укажите ровно 6 цифр PIN-кода со страницы /tv.');
    }

    $screen_code = (string) $form_state->getValue('screen_code');
    $allowed = $this->screenRegistry->getAllowedForAccount($this->currentUser());
    if (!isset($allowed[$screen_code])) {
      $form_state->setErrorByName('screen_code', 'Нет прав на привязку выбранного инфоэкрана.');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $paired = $this->tokenManager->pairByPin(
      (string) $form_state->getValue('pairing_code'),
      (string) $form_state->getValue('screen_code'),
      (string) $form_state->getValue('label'),
      (string) $form_state->getValue('allowed_ips'),
      (int) $this->currentUser()->id(),
    );

    if (!$paired) {
      $this->messenger()->addError('Активная сессия /tv с таким PIN-кодом не найдена или истёк срок её ожидания (30 мин). Обновите страницу /tv на телевизоре.');
      return;
    }

    $this->messenger()->addStatus(sprintf(
      'Устройство «%s» успешно привязано к инфоэкрану «%s». Телевизор переключится автоматически.',
      $paired['label'],
      $paired['screen_code'],
    ));
  }

}
