<?php

declare(strict_types=1);

namespace Drupal\puls_core\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_core\Registry\SectionRegistry;
use Drupal\puls_core\Registry\WidgetRegistry;
use Drupal\puls_storage\Repository\CompanyRepository;
use Drupal\user\Entity\User;
use Symfony\Component\DependencyInjection\ContainerInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: обратная форма массовой выдачи доступа">
// Назначение: при появлении нового графика или новой компании позволяет в одном окне
// выбрать виджет или предприятие и отметить всех сотрудников, которым сразу открывается доступ.
//</editor-fold>

/**
 * Форма массовой выдачи доступа со стороны виджета или компании.
 */
final class GrantAccessForm extends FormBase {

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly CompanyRepository $companyRepository,
    private readonly SectionRegistry $sectionRegistry,
    private readonly WidgetRegistry $widgetRegistry,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_core.access_manager'),
      $container->get('puls_storage.company_repository'),
      $container->get('puls_core.section_registry'),
      $container->get('puls_core.widget_registry'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'puls_core_grant_access_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'puls_core/access-matrix';
    $form['#prefix'] = '<div id="puls-grant-form-wrapper">';
    $form['#suffix'] = '</div>';

    $target_type = (string) ($form_state->getValue('target_type') ?? 'widget');

    $form['target_type'] = [
      '#type' => 'radios',
      '#title' => 'Тип объекта доступа',
      '#options' => [
        'widget' => 'Виджет (конкретный график или таблица)',
        'company' => 'Предприятие / контекст',
      ],
      '#default_value' => $target_type,
      '#ajax' => [
        'callback' => '::ajaxRefresh',
        'wrapper' => 'puls-grant-form-wrapper',
      ],
    ];

    if ($target_type === 'company') {
      $options = [];
      foreach ($this->accessManager->getDashboardCompanies() as $company) {
        $options[(string) $company->id] = $company->short_name . ' (' . $company->name . ')';
      }
      $default_target = (string) ($form_state->getValue('company_target') ?? array_key_first($options));
      $form['company_target'] = [
        '#type' => 'select',
        '#title' => 'Выберите предприятие',
        '#options' => $options,
        '#default_value' => $default_target,
        '#ajax' => [
          'callback' => '::ajaxRefresh',
          'wrapper' => 'puls-grant-form-wrapper',
        ],
      ];
      $selected_uids = $default_target ? $this->accessManager->getUsersForCompany((int) $default_target) : [];
    }
    else {
      $options = [];
      foreach ($this->sectionRegistry->getAll() as $section_id => $section) {
        $group_options = [];
        foreach ($this->widgetRegistry->getBySection($section_id) as $wid => $widget) {
          $group_options[$wid] = $widget['title'];
        }
        if ($group_options !== []) {
          $options[$section['title']] = $group_options;
        }
      }
      $all_widget_ids = array_keys($this->widgetRegistry->getAll());
      $default_target = (string) ($form_state->getValue('widget_target') ?? ($all_widget_ids[0] ?? ''));
      $form['widget_target'] = [
        '#type' => 'select',
        '#title' => 'Выберите виджет',
        '#options' => $options,
        '#default_value' => $default_target,
        '#ajax' => [
          'callback' => '::ajaxRefresh',
          'wrapper' => 'puls-grant-form-wrapper',
        ],
      ];
      $selected_uids = $default_target !== '' ? $this->accessManager->getUsersForWidget($default_target) : [];
    }

    // Список активных не-административных сотрудников.
    $uids = \Drupal::entityTypeManager()->getStorage('user')->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', 0, '>')
      ->condition('status', 1)
      ->sort('name', 'ASC')
      ->execute();
    /** @var \Drupal\user\UserInterface[] $accounts */
    $accounts = User::loadMultiple($uids);

    $user_options = [];
    foreach ($accounts as $account) {
      if ($account->hasRole('administrator')) {
        continue;
      }
      $role_hint = $account->hasRole('analyst') ? 'Аналитик' : 'Сотрудник';
      $user_options[(int) $account->id()] = $account->getDisplayName() . ' (' . $role_hint . ')';
    }

    $form['users_tools'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['cluster']],
      'select_all' => [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => 'Выбрать всех',
        '#attributes' => [
          'type' => 'button',
          'class' => ['button', 'button--small'],
          'data-puls-toggle-target' => 'users',
          'data-puls-toggle-state' => '1',
        ],
      ],
      'clear_all' => [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => 'Снять всех',
        '#attributes' => [
          'type' => 'button',
          'class' => ['button', 'button--small'],
          'data-puls-toggle-target' => 'users',
          'data-puls-toggle-state' => '0',
        ],
      ],
    ];

    $form['users'] = [
      '#type' => 'checkboxes',
      '#title' => 'Кому открыт доступ (администраторы имеют доступ всегда)',
      '#options' => $user_options,
      '#default_value' => array_intersect($selected_uids, array_keys($user_options)),
    ];

    // Обнуляем пользовательский ввод при AJAX-смене целевого объекта, чтобы применился новый #default_value.
    $trigger = $form_state->getTriggeringElement()['#name'] ?? '';
    if (in_array($trigger, ['target_type', 'company_target', 'widget_target'], TRUE)) {
      $input = $form_state->getUserInput();
      unset($input['users']);
      $form_state->setUserInput($input);
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => 'Применить доступ к выбранному объекту',
      '#button_type' => 'primary',
    ];

    return $form;
  }

  /**
   * AJAX-колбэк обновления списка сотрудников при смене цели.
   */
  public function ajaxRefresh(array &$form, FormStateInterface $form_state): array {
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $target_type = (string) $form_state->getValue('target_type');
    $checked = array_filter((array) $form_state->getValue('users'));
    $uids = array_map('intval', array_keys($checked));

    if ($target_type === 'company') {
      $company_id = (int) $form_state->getValue('company_target');
      $this->accessManager->setCompanyUsers($company_id, $uids);
      $company = $this->companyRepository->getById($company_id);
      $this->messenger()->addStatus(sprintf('Доступ к предприятию «%s» открыт для %d сотрудников.', $company->short_name ?? (string) $company_id, count($uids)));
    }
    else {
      $widget_id = (string) $form_state->getValue('widget_target');
      $this->accessManager->setWidgetUsers($widget_id, $uids);
      $widget = $this->widgetRegistry->get($widget_id);
      $this->messenger()->addStatus(sprintf('Доступ к виджету «%s» открыт для %d сотрудников.', $widget['title'] ?? $widget_id, count($uids)));
    }
  }

}
