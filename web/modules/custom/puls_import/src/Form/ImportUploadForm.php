<?php

declare(strict_types=1);

namespace Drupal\puls_import\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\puls_import\Service\ImportDataHelper;
use Drupal\puls_import\Service\ImportPipelineService;
use Drupal\puls_import\Service\V2\IngestV2Service;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Форма ручной загрузки одиночного JSON-файла выгрузки 1С (v1 scrum_*.json или конверт v2).
 */
final class ImportUploadForm extends FormBase {

  public function __construct(
    private readonly ImportPipelineService $pipeline,
    private readonly IngestV2Service $ingestV2,
    private readonly ImportDataHelper $dataHelper,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_import.pipeline'),
      $container->get('puls_import.v2_service'),
      $container->get('puls_import.data_helper'),
    );
  }

  public function getFormId(): string {
    return 'puls_import_upload_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attributes']['enctype'] = 'multipart/form-data';

    $form['json_file'] = [
      '#type' => 'file',
      '#title' => 'JSON-файл выгрузки из 1С (v1 scrum_*.json или конверт v2)',
      '#description' => 'Автоматически распознаётся либо одна из 26 масок v1, либо пакет конверта v2 (schema_version: "2.0").',
    ];

    $form['dry_run'] = [
      '#type' => 'checkbox',
      '#title' => 'Пробный прогон (Dry-Run, только для конверта v2 — без записи в БД)',
      '#default_value' => FALSE,
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => 'Загрузить и импортировать',
      '#button_type' => 'primary',
    ];

    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $files = $this->getRequest()->files->get('files', []);
    $uploaded = $files['json_file'] ?? NULL;
    if (!$uploaded || !$uploaded->isValid()) {
      $this->messenger()->addError('Выберите корректный JSON-файл для загрузки.');
      return;
    }

    $originalName = $uploaded->getClientOriginalName();
    $realPath = $uploaded->getRealPath();
    $raw = @file_get_contents($realPath);

    if ($raw !== FALSE) {
      try {
        $decoded = $this->dataHelper->decodeJson($raw);
        if (($decoded['schema_version'] ?? '') === '2.0' && !empty($decoded['stream'])) {
          $dryRun = (bool) $form_state->getValue('dry_run');
          $res = $this->ingestV2->ingest((string) $decoded['stream'], $decoded, ['dry_run' => $dryRun]);
          $status = (string) ($res['status'] ?? 'error');
          if (in_array($status, ['success', 'unchanged', 'duplicate_batch', 'dry_run'], TRUE)) {
            $this->messenger()->addStatus(sprintf(
              'Пакет v2 «%s» (поток %s, статус %s): %s',
              $originalName,
              (string) ($res['stream'] ?? ''),
              $status,
              (string) ($res['message'] ?? '')
            ));
          }
          else {
            $errors = !empty($res['errors']) ? ' ' . implode(' ', (array) $res['errors']) : '';
            $this->messenger()->addError(sprintf(
              'Ошибка пакета v2 «%s» (%s): %s%s',
              $originalName,
              $status,
              (string) ($res['message'] ?? ''),
              $errors
            ));
          }
          return;
        }
      }
      catch (\Throwable) {
        // Ошибку разбора передаём в стандартный конвейер v1 для архивации и логирования.
      }
    }

    $res = $this->pipeline->importUploadedFile($realPath, $originalName);

    if ($res['status'] === 'success') {
      $this->messenger()->addStatus(sprintf(
        'Файл «%s» (поток %s) успешно импортирован: %d записей.',
        $originalName,
        $res['stream_id'],
        $res['records']
      ));
    }
    else {
      $this->messenger()->addError(sprintf(
        'Ошибка импорта «%s»: %s',
        $originalName,
        $res['message']
      ));
    }
  }

}
