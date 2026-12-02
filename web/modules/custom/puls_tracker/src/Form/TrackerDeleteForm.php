<?php

declare(strict_types=1);

namespace Drupal\puls_tracker\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\puls_tracker\Service\TrackerService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Форма подтверждения удаления ссылки трекера.
 */
final class TrackerDeleteForm extends ConfirmFormBase {

  private ?object $link = NULL;

  public function __construct(
    private readonly TrackerService $trackerService,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self($container->get('puls_tracker.service'));
  }

  public function getFormId(): string {
    return 'puls_tracker_delete_form';
  }

  public function getQuestion(): string {
    return sprintf('Удалить ссылку трекера «%s» (#%d)?', $this->link?->title ?? '', (int) ($this->link?->id ?? 0));
  }

  public function getDescription(): string {
    return 'Будут удалены ссылка и вся история переходов. Напечатанные QR-коды начнут перенаправлять на https://kccc.group.';
  }

  public function getCancelUrl(): Url {
    return Url::fromRoute('puls_tracker.admin');
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?int $id = NULL): array {
    $this->link = $id !== NULL ? $this->trackerService->getLink($id) : NULL;
    if (!$this->link) {
      throw new NotFoundHttpException();
    }
    $form['link_id'] = ['#type' => 'value', '#value' => (int) $this->link->id];
    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = (int) $form_state->getValue('link_id');
    $this->trackerService->deleteLink($id);
    $this->messenger()->addStatus('Ссылка #' . $id . ' удалена.');
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
