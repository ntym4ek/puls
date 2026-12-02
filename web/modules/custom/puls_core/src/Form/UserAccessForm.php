<?php

declare(strict_types=1);

namespace Drupal\puls_core\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_core\Registry\SectionRegistry;
use Drupal\puls_core\Registry\WidgetRegistry;
use Drupal\puls_storage\Repository\CompanyRepository;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: форма настройки персонального белого списка сотрудника">
// Назначение: позволяет администратору выбрать системный уровень прав сотрудника (просмотр / аналитик),
// разрешённые предприятия и конкретные виджеты (включая быстрое заполнение по пресетам).
//</editor-fold>

/**
 * Форма настройки матрицы доступа конкретного пользователя.
 */
final class UserAccessForm extends FormBase {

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
    return 'puls_core_user_access_form';
  }

  /**
   * Заголовок вкладки профиля.
   */
  public function title(UserInterface $user): string {
    return 'Права в портале Puls: ' . $user->getDisplayName();
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?UserInterface $user = NULL): array {
    if (!$user) {
      return ['#markup' => '<p>Пользователь не найден.</p>'];
    }

    $form['#attached']['library'][] = 'puls_core/access-matrix';
    $form['uid'] = ['#type' => 'value', '#value' => (int) $user->id()];

    if ($user->hasRole('administrator')) {
      $form['admin_notice'] = [
        '#markup' => '<p><strong>Учётная запись имеет системную роль Администратор:</strong> полный доступ ко всем предприятиям, виджетам и настройкам открыт автоматически и не ограничивается белым списком.</p>',
      ];
      return $form;
    }

    $form['access_level'] = [
      '#type' => 'radios',
      '#title' => 'Уровень полномочий сотрудника',
      '#options' => [
        'viewer' => 'Сотрудник (просмотр разрешённых графиков и экспорт)',
        'analyst' => 'Аналитик / Редактор (дополнительно разрешён ввод ручных данных и комментариев)',
      ],
      '#default_value' => $user->hasRole('analyst') ? 'analyst' : 'viewer',
    ];

    // --- Предприятия и контексты --------------------------------------------
    $company_options = [];
    foreach ($this->accessManager->getDashboardCompanies() as $company) {
      $company_options[(int) $company->id] = $company->short_name . ' (' . $company->name . ')';
    }
    $current_companies = $this->accessManager->getAllowedCompanyIds($user);

    $form['companies_wrapper'] = [
      '#type' => 'details',
      '#title' => 'Разрешённые предприятия и контексты',
      '#open' => TRUE,
    ];
    $build_btn = static fn(string $label, array $attrs): array => [
      '#type' => 'html_tag',
      '#tag' => 'button',
      '#value' => $label,
      '#attributes' => ['type' => 'button', 'class' => ['button', 'button--small']] + $attrs,
    ];

    $form['companies_wrapper']['companies_tools'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['cluster']],
      'select_all' => $build_btn('Выбрать все предприятия', [
        'data-puls-toggle-target' => 'companies',
        'data-puls-toggle-state' => '1',
      ]),
      'clear_all' => $build_btn('Снять все', [
        'data-puls-toggle-target' => 'companies',
        'data-puls-toggle-state' => '0',
      ]),
    ];
    $form['companies_wrapper']['companies'] = [
      '#type' => 'checkboxes',
      '#options' => $company_options,
      '#default_value' => $current_companies,
    ];

    // --- Пресеты виджетов ---------------------------------------------------
    $presets_container = [
      '#type' => 'container',
      '#attributes' => ['class' => ['cluster']],
    ];
    foreach ($this->widgetRegistry->getAccessPresets() as $key => $preset) {
      $presets_container['preset_' . $key] = $build_btn((string) $preset['label'], [
        'data-puls-preset-widgets' => json_encode($preset['widgets'], JSON_UNESCAPED_UNICODE),
      ]);
    }
    $presets_container['clear_widgets'] = $build_btn('Снять все виджеты', [
      'data-puls-toggle-target' => 'widgets',
      'data-puls-toggle-state' => '0',
    ]);

    $form['widgets_intro'] = [
      '#type' => 'item',
      '#title' => 'Быстрые шаблоны виджетов (нажимайте для автозаполнения галочек ниже)',
      'tools' => $presets_container,
    ];

    $allowed_widgets = array_flip($this->accessManager->getAllowedWidgetIds($user));
    $form['sections'] = ['#tree' => TRUE];

    foreach ($this->sectionRegistry->getAll() as $section_id => $section) {
      $section_widgets = $this->widgetRegistry->getBySection($section_id);
      if ($section_widgets === []) {
        continue;
      }

      $form['sections'][$section_id] = [
        '#type' => 'details',
        '#title' => $section['title'] . ' (' . count($section_widgets) . ')',
        '#open' => TRUE,
      ];

      foreach ($section_widgets as $widget_id => $widget) {
        $tags = [];
        if (!empty($widget['sensitive'])) {
          $tags[] = 'конфиденциально';
        }
        if (!empty($widget['editable'])) {
          $tags[] = 'ручной ввод';
        }
        $suffix = $tags ? ' [' . implode(', ', $tags) . ']' : '';

        $form['sections'][$section_id][$widget_id] = [
          '#type' => 'checkbox',
          '#title' => $widget['title'] . $suffix,
          '#default_value' => isset($allowed_widgets[$widget_id]) ? 1 : 0,
          '#attributes' => ['data-puls-widget-id' => $widget_id],
        ];
      }
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => 'Сохранить права доступа',
      '#button_type' => 'primary',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $form_state->getValue('uid');
    /** @var \Drupal\user\UserInterface|null $account */
    $account = \Drupal::entityTypeManager()->getStorage('user')->load($uid);
    if (!$account) {
      return;
    }

    if (!$account->hasRole('administrator')) {
      $level = (string) $form_state->getValue('access_level');
      if ($level === 'analyst' && !$account->hasRole('analyst')) {
        $account->addRole('analyst');
        $account->save();
      }
      elseif ($level === 'viewer' && $account->hasRole('analyst')) {
        $account->removeRole('analyst');
        $account->save();
      }
    }

    $companies = array_filter((array) $form_state->getValue('companies'));
    $this->accessManager->setUserCompanies($uid, array_map('intval', array_keys($companies)));

    $widget_ids = [];
    foreach ((array) $form_state->getValue('sections') as $section_widgets) {
      if (!is_array($section_widgets)) {
        continue;
      }
      foreach ($section_widgets as $widget_id => $checked) {
        if (!empty($checked)) {
          $widget_ids[] = (string) $widget_id;
        }
      }
    }
    $this->accessManager->setUserWidgets($uid, $widget_ids);

    $this->messenger()->addStatus(sprintf(
      'Права для сотрудника «%s» сохранены (предприятий: %d, виджетов: %d).',
      $account->getDisplayName(),
      count($companies),
      count($widget_ids),
    ));
  }

}
