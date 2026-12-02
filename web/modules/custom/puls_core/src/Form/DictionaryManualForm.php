<?php

declare(strict_types=1);

namespace Drupal\puls_core\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\puls_storage\Repository\CompanyRepository;
use Drupal\puls_storage\Repository\DictionaryManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: форма добавления и редактирования ручных записей справочника">
// Назначение: позволяет аналитикам и администраторам управлять ручными справочниками
// (статьями БДР, БДДС, валютами, ручными направлениями), не затрагивая записи из 1С:ERP и 1С:Бухгалтерии.
// Поддерживает иерархический выбор родительского узла с защитой от циклических связей.
//</editor-fold>

/**
 * Форма редактирования ручной записи справочника портала Puls.
 */
final class DictionaryManualForm extends FormBase {

  public function __construct(
    private readonly DictionaryManager $dictionaryManager,
    private readonly CompanyRepository $companyRepository,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_storage.dictionary_manager'),
      $container->get('puls_storage.company_repository'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'puls_core_dictionary_manual_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $vocab = 'bdr_item', int $id = 0): array {
    $def = $this->dictionaryManager->getDefinition($vocab);
    $item = $id > 0 ? $this->dictionaryManager->findById($vocab, $id) : NULL;

    $back_url = Url::fromRoute('puls_core.dictionary_list', ['vocab' => $vocab]);
    $card_title = htmlspecialchars($def['label'], ENT_QUOTES, 'UTF-8');
    $card_subtitle = $id > 0
      ? sprintf('Редактирование записи #%d', $id)
      : 'Добавление новой ручной записи';

    $form['#prefix'] = '<div class="puls-admin-page"><section class="b11-card puls-admin-card puls-dict-form-card">'
      . '<header class="b11-card__header puls-admin-card__header">'
      . '<div><h1 class="puls-dict-card__title">' . $card_title . '</h1>'
      . '<p class="puls-admin-card__desc">' . $card_subtitle . '</p></div>'
      . '<a href="' . $back_url->toString() . '" class="button button--outline button--sm">← К справочнику</a>'
      . '</header><div class="b11-card__body">';
    $form['#suffix'] = '</div></section></div>';

    $form['vocab'] = ['#type' => 'value', '#value' => $vocab];
    $form['item_id'] = ['#type' => 'value', '#value' => $id];

    $form['name'] = [
      '#type' => 'textfield',
      '#title' => 'Наименование',
      '#required' => TRUE,
      '#default_value' => $item->name ?? '',
    ];

    if (in_array('code', $def['extra_fields'], TRUE)) {
      $form['code'] = [
        '#type' => 'textfield',
        '#title' => 'Символьный код',
        '#maxlength' => 32,
        '#default_value' => $item->code ?? '',
        '#description' => 'Необязательный служебный код статьи (до 32 символов).',
      ];
    }

    if ($def['has_company']) {
      $company_opts = [0 => 'Общая для всех предприятий'];
      foreach ($this->companyRepository->getAll(TRUE) as $c) {
        $company_opts[(int) $c->id] = $c->short_name;
      }
      $form['company_id'] = [
        '#type' => 'select',
        '#title' => 'Предприятие',
        '#options' => $company_opts,
        '#default_value' => (int) ($item->company_id ?? 0),
      ];
    }

    if ($def['has_parent']) {
      $parents = $this->buildParentOptions($vocab, $id);
      $form['parent_id'] = [
        '#type' => 'select',
        '#title' => 'Родительская статья / узел',
        '#options' => $parents,
        '#default_value' => (int) ($item->parent_id ?? 0),
      ];
    }

    if (in_array('sort_order', $def['extra_fields'], TRUE)) {
      $form['sort_order'] = [
        '#type' => 'number',
        '#title' => 'Порядок сортировки',
        '#default_value' => (int) ($item->sort_order ?? 0),
      ];
    }

    if ($vocab === 'currency') {
      $form['iso_code'] = [
        '#type' => 'textfield',
        '#title' => 'Код ISO 4217',
        '#required' => TRUE,
        '#maxlength' => 8,
        '#default_value' => $item->iso_code ?? '',
      ];
    }

    if ($def['has_active']) {
      $form['is_active'] = [
        '#type' => 'checkbox',
        '#title' => 'Активна',
        '#default_value' => $item ? (int) $item->is_active : 1,
      ];
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $id > 0 ? 'Сохранить изменения' : 'Создать запись',
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => 'Назад к справочнику',
      '#url' => $back_url,
      '#attributes' => ['class' => ['button', 'button--outline']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $vocab = (string) $form_state->getValue('vocab');
    $id = (int) $form_state->getValue('item_id');
    $def = $this->dictionaryManager->getDefinition($vocab);

    $data = [
      'id' => $id,
      'name' => trim((string) $form_state->getValue('name')),
    ];
    if (in_array('code', $def['extra_fields'], TRUE)) {
      $data['code'] = trim((string) $form_state->getValue('code'));
    }
    if ($def['has_company']) {
      $data['company_id'] = (int) $form_state->getValue('company_id');
    }
    if ($def['has_source']) {
      $data['source_system'] = 'manual';
    }
    if ($def['has_parent']) {
      $data['parent_id'] = (int) $form_state->getValue('parent_id');
    }
    if (in_array('sort_order', $def['extra_fields'], TRUE)) {
      $data['sort_order'] = (int) $form_state->getValue('sort_order');
    }
    if ($vocab === 'currency') {
      $data['iso_code'] = strtoupper(trim((string) $form_state->getValue('iso_code')));
    }
    if ($def['has_active']) {
      $data['is_active'] = (int) (bool) $form_state->getValue('is_active');
    }

    $this->dictionaryManager->saveManual($vocab, $data);
    $this->messenger()->addStatus(sprintf('Запись справочника «%s» сохранена.', $def['label']));
    $form_state->setRedirect('puls_core.dictionary_list', ['vocab' => $vocab]);
  }

  /**
   * Строит иерархический список допустимых родительских узлов без циклов.
   *
   * @return array<int, string>
   */
  private function buildParentOptions(string $vocab, int $current_id): array {
    $all_items = $this->dictionaryManager->findAll($vocab);
    $by_parent = [];
    foreach ($all_items as $candidate) {
      $pid = (int) ($candidate->parent_id ?? 0);
      if ($pid > 0 && !isset($all_items[$pid])) {
        $pid = 0;
      }
      $by_parent[$pid][] = $candidate;
    }

    // Собираем текущую запись и всех её потомков, чтобы исключить образование цикла.
    $excluded_ids = [];
    if ($current_id > 0) {
      $collect_subtree = function (int $node_id) use (&$collect_subtree, &$excluded_ids, $by_parent): void {
        if (isset($excluded_ids[$node_id])) {
          return;
        }
        $excluded_ids[$node_id] = TRUE;
        foreach ($by_parent[$node_id] ?? [] as $child) {
          $collect_subtree((int) $child->id);
        }
      };
      $collect_subtree($current_id);
    }

    $options = [0 => '— Верхний уровень —'];
    $visited = [];
    $walk = function (int $parent_id, int $depth) use (&$walk, &$options, &$visited, $by_parent, $excluded_ids): void {
      foreach ($by_parent[$parent_id] ?? [] as $node) {
        $nid = (int) $node->id;
        if (isset($visited[$nid]) || isset($excluded_ids[$nid])) {
          continue;
        }
        $visited[$nid] = TRUE;
        $prefix = $depth > 0 ? str_repeat('— ', $depth) : '';
        $label = trim((string) $node->name) !== '' ? (string) $node->name : '(без названия)';
        $options[$nid] = $prefix . $label;
        $walk($nid, $depth + 1);
      }
    };
    $walk(0, 0);

    return $options;
  }

}
