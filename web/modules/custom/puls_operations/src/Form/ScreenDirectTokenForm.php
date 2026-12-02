<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\puls_operations\Screen\KioskTokenManager;
use Drupal\puls_operations\Screen\ScreenRegistry;
use Symfony\Component\DependencyInjection\ContainerInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: форма создания прямой защищённой ссылки /sc/{code}?k=<token>">
// Назначение: генерирует долгоживущий токен для Smart TV или киоск-браузеров с передачей
// URL-параметра ?k=, фиксируемого в HttpOnly-cookie при первом открытии экрана.
//</editor-fold>

/**
 * Форма выпуска прямой ссылки доступа для киоска.
 */
final class ScreenDirectTokenForm extends FormBase {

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
    return 'puls_operations_screen_direct_token_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $options = [];
    foreach ($this->screenRegistry->getAllowedForAccount($this->currentUser()) as $code => $screen) {
      $options[$code] = $screen['title'];
    }

    $form['screen_code'] = [
      '#type' => 'select',
      '#title' => 'Инфоэкран для прямой ссылки',
      '#options' => $options,
      '#empty_option' => '— Выберите инфоэкран —',
      '#required' => TRUE,
    ];

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => 'Метка устройства / помещения',
      '#placeholder' => 'Например: Приёмная директора / ПК КПП',
      '#maxlength' => 120,
    ];

    $form['allowed_ips'] = [
      '#type' => 'textfield',
      '#title' => 'Ограничение по IP / CIDR (необязательно)',
      '#placeholder' => 'Например: 192.168.10.25, 10.0.0.0/24',
      '#maxlength' => 255,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => 'Создать защищённую ссылку',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $screen_code = (string) $form_state->getValue('screen_code');
    $allowed = $this->screenRegistry->getAllowedForAccount($this->currentUser());
    if (!isset($allowed[$screen_code])) {
      $form_state->setErrorByName('screen_code', 'Нет прав на выпуск токена для выбранного инфоэкрана.');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $created = $this->tokenManager->createDirectToken(
      (string) $form_state->getValue('screen_code'),
      (string) $form_state->getValue('label'),
      (string) $form_state->getValue('allowed_ips'),
      (int) $this->currentUser()->id(),
    );

    $url = Url::fromRoute('puls_operations.screen_view', ['code' => $created['screen_code']], [
      'query' => ['k' => $created['token']],
      'absolute' => TRUE,
    ])->toString();

    $this->getRequest()->getSession()->set('puls_operations.generated_kiosk_url', $url);
    $this->messenger()->addStatus('Создана защищённая ссылка доступа к инфоэкрану (сохраните её сейчас — сам токен в открытом виде больше не отображается).');
  }

}
