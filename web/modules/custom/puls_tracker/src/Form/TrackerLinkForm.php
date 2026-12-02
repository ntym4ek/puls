<?php

declare(strict_types=1);

namespace Drupal\puls_tracker\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\puls_tracker\Service\TrackerService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Форма создания и редактирования отслеживаемой QR/URL-ссылки.
 */
final class TrackerLinkForm extends FormBase {

  public function __construct(
    private readonly TrackerService $trackerService,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self($container->get('puls_tracker.service'));
  }

  public function getFormId(): string {
    return 'puls_tracker_link_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?int $id = NULL): array {
    $link = NULL;
    if ($id !== NULL) {
      $link = $this->trackerService->getLink($id);
      if (!$link) {
        throw new NotFoundHttpException();
      }
      $form['#title'] = 'Редактирование ссылки #' . $id;
    }

    $form['link_id'] = [
      '#type' => 'value',
      '#value' => $id,
    ];

    $form['title'] = [
      '#type' => 'textfield',
      '#title' => 'Название (например, Канистра. Грандсил)',
      '#default_value' => $link ? (string) $link->title : '',
      '#maxlength' => 255,
      '#required' => TRUE,
    ];

    $form['outbound_url'] = [
      '#type' => 'url',
      '#title' => 'Целевой URL перенаправления',
      '#description' => 'Если поле не заполнено, сработает резервный адрес https://kccc.group.',
      '#default_value' => $link ? (string) $link->outbound_url : '',
      '#maxlength' => 1024,
    ];

    $form['source_name'] = [
      '#type' => 'textfield',
      '#title' => 'Источник / Канал (этикетка, сайт, Telegram, ВК/ОК)',
      '#default_value' => $link ? (string) $link->source_name : '',
      '#maxlength' => 128,
    ];

    $form['note'] = [
      '#type' => 'textarea',
      '#title' => 'Примечание маркетолога',
      '#default_value' => $link ? (string) ($link->note ?? '') : '',
      '#rows' => 3,
    ];

    $form['is_active'] = [
      '#type' => 'checkbox',
      '#title' => 'Ссылка активна (при отключении перенаправляет на https://kccc.group)',
      '#default_value' => $link ? (int) $link->is_active : 1,
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $link ? 'Сохранить изменения' : 'Создать ссылку',
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => 'Отмена',
      '#url' => Url::fromRoute('puls_tracker.admin'),
      '#attributes' => ['class' => ['button', 'button--outline']],
    ];

    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = $form_state->getValue('link_id');
    $values = [
      'title' => (string) $form_state->getValue('title'),
      'outbound_url' => (string) $form_state->getValue('outbound_url'),
      'source_name' => (string) $form_state->getValue('source_name'),
      'note' => (string) $form_state->getValue('note'),
      'is_active' => !empty($form_state->getValue('is_active')),
    ];

    if ($id !== NULL) {
      $this->trackerService->updateLink((int) $id, $values);
      $this->messenger()->addStatus('Ссылка #' . (int) $id . ' обновлена.');
    }
    else {
      $newId = $this->trackerService->createLink($values + ['uid' => (int) $this->currentUser()->id()]);
      $this->messenger()->addStatus('Создана ссылка трекера /tracker/' . $newId . '.');
    }

    $form_state->setRedirect('puls_tracker.admin');
  }

}
