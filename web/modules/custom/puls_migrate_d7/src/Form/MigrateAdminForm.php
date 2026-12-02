<?php

declare(strict_types=1);

namespace Drupal\puls_migrate_d7\Form;

use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\puls_migrate_d7\Service\LegacyConnectionFactory;
use Drupal\puls_migrate_d7\Service\MigrationRunner;
use Drupal\puls_migrate_d7\Service\MigrationVerifier;
use Drupal\puls_migrate_d7\Service\SqlDumpImporter;
use Symfony\Component\DependencyInjection\ContainerInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: веб-форма управления миграцией D7 и импортом бэкапов">
// Назначение: предоставляет администратору в интерфейсе /admin/puls/migrate диагностику подключения
// к исходной БД D7, выбор источника (legacy или боевой SQL-дамп), повторный безопасный прогон с
// опцией сохранения настроенных прав (preserve_access) и мгновенную сверку контрольных сумм.
//</editor-fold>

/**
 * Административная форма миграции из Drupal 7 и загрузки продакшен-дампов БД.
 */
final class MigrateAdminForm extends FormBase {

  public function __construct(
    private readonly Connection $database,
    private readonly LegacyConnectionFactory $connectionFactory,
    private readonly SqlDumpImporter $dumpImporter,
    private readonly MigrationRunner $runner,
    private readonly MigrationVerifier $verifier,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('database'),
      $container->get('puls_migrate_d7.connection_factory'),
      $container->get('puls_migrate_d7.dump_importer'),
      $container->get('puls_migrate_d7.runner'),
      $container->get('puls_migrate_d7.verifier'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'puls_migrate_d7_admin_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $override = $this->extractOverride($form_state);
    try {
      $legacy = $this->connectionFactory->getConnection('legacy', $override);
      $sourceInfo = $this->connectionFactory->inspectSource($legacy);
    }
    catch (\Throwable $e) {
      $sourceInfo = ['ok' => FALSE, 'error' => $e->getMessage(), 'database' => '', 'host' => '', 'port' => '', 'counts' => []];
    }

    $form['intro'] = [
      '#type' => 'markup',
      '#markup' => '<p>Инструмент переноса данных из Drupal 7 (<code>dash</code>) и повторного обновления из продакшен-бэкапа. '
        . 'Для крупных боевых дампов рекомендуется CLI-команда: <code>drush puls:import-d7-dump C:/path/to/prod.sql.gz --preserve-access</code>.</p>',
    ];

    // Сводка текущего состояния БД источник vs цель.
    $form['diagnostics'] = [
      '#type' => 'details',
      '#title' => 'Сводка базы-источника (D7) и целевой базы (Puls)',
      '#open' => TRUE,
    ];

    if ($sourceInfo['ok']) {
      $c = $sourceInfo['counts'];
      $form['diagnostics']['source_table'] = [
        '#type' => 'table',
        '#header' => ['Параметр / Таблица', 'Источник D7 (' . $sourceInfo['database'] . ')', 'Целевая БД Puls'],
        '#rows' => [
          ['Активные пользователи (uid>1, status=1)', $c['users_active'], (int) $this->database->query('SELECT COUNT(*) FROM {users_field_data} WHERE uid > 1 AND status = 1 AND default_langcode = 1')->fetchField()],
          ['Отключённые пользователи D7 (пропускаются)', $c['users_blocked'], 'не переносятся'],
          ['Компании / Справочник клиентов', $c['terms'] . ' терминов всего', (int) $this->database->query('SELECT COUNT(*) FROM {puls_client}')->fetchField() . ' клиентов / ' . (int) $this->database->query('SELECT COUNT(*) FROM {puls_nomenclature}')->fetchField() . ' ном.'],
          ['Отгрузки + Выпуск АХ (eck_ship + eck_plan + eck_production)', (($c['eck_ship'] ?? 0) + ($c['eck_plan'] ?? 0) + ($c['eck_production'] ?? 0)), (int) $this->database->query('SELECT COUNT(*) FROM {puls_trade_production}')->fetchField()],
          ['Движение ДС (eck_cash_income + eck_cash_outcome)', (($c['eck_cash_income'] ?? 0) + ($c['eck_cash_outcome'] ?? 0)), (int) $this->database->query('SELECT COUNT(*) FROM {puls_cash_flow}')->fetchField()],
          ['KPI / Бюджеты / Долги (puls_kpi_metric)', ($c['eck_debt'] ?? 0) . ' долг + руч./выруч.', (int) $this->database->query('SELECT COUNT(*) FROM {puls_kpi_metric}')->fetchField()],
          ['Банковские выписки (puls_bank_doc)', ($c['eck_bank_doc'] ?? 0), (int) $this->database->query('SELECT COUNT(*) FROM {puls_bank_doc}')->fetchField()],
          ['Дебиторка УПД / Остатки / Цены КНР / Регистрации', (($c['eck_debt_realization'] ?? 0) + ($c['eck_remains'] ?? 0) + ($c['eck_analog_price'] ?? 0) + ($c['eck_registration'] ?? 0)), (int) $this->database->query('SELECT COUNT(*) FROM {puls_debt_realization}')->fetchField() . ' / ' . (int) $this->database->query('SELECT COUNT(*) FROM {puls_remains}')->fetchField() . ' / ' . (int) $this->database->query('SELECT COUNT(*) FROM {puls_analog_price}')->fetchField() . ' / ' . (int) $this->database->query('SELECT COUNT(*) FROM {puls_registration}')->fetchField()],
        ],
      ];
    }
    else {
      $form['diagnostics']['error'] = [
        '#markup' => '<div class="messages messages--error">Источник D7 недоступен: ' . htmlspecialchars((string) ($sourceInfo['error'] ?? implode(', ', $sourceInfo['missing_tables'] ?? []))) . '</div>',
      ];
    }

    // Параметры альтернативной БД или файла дампа.
    $form['source_settings'] = [
      '#type' => 'details',
      '#title' => 'Источник продакшен-бэкапа (опционально вместо legacy)',
      '#open' => FALSE,
    ];
    $form['source_settings']['dump_path'] = [
      '#type' => 'textfield',
      '#title' => 'Путь к файлу дампа (.sql или .sql.gz) на сервере',
      '#description' => 'Если заполнено — файл будет развёрнут в указанную ниже БД перед миграцией.',
      '#default_value' => '',
    ];
    $form['source_settings']['db_host'] = [
      '#type' => 'textfield',
      '#title' => 'Хост MySQL источника',
      '#placeholder' => '127.127.126.5',
      '#default_value' => '',
    ];
    $form['source_settings']['db_port'] = [
      '#type' => 'textfield',
      '#title' => 'Порт MySQL',
      '#placeholder' => '3306',
      '#default_value' => '',
    ];
    $form['source_settings']['db_name'] = [
      '#type' => 'textfield',
      '#title' => 'Имя базы данных D7 (например dash_prod)',
      '#default_value' => '',
    ];
    $form['source_settings']['db_user'] = [
      '#type' => 'textfield',
      '#title' => 'Пользователь БД',
      '#placeholder' => 'root',
      '#default_value' => '',
    ];
    $form['source_settings']['db_pass'] = [
      '#type' => 'password',
      '#title' => 'Пароль БД',
    ];

    $form['options'] = [
      '#type' => 'fieldset',
      '#title' => 'Параметры запуска миграции',
    ];
    $form['options']['only'] = [
      '#type' => 'select',
      '#title' => 'Объём запуска',
      '#options' => [
        'all' => 'Полная миграция (пользователи, справочники, витрины, реестры)',
        'users' => 'Только активные пользователи и права доступа',
        'dictionaries' => 'Только 11 плоских справочников',
        'facts,registries' => 'Только витрины фактов и реестры (данные)',
      ],
      '#default_value' => 'all',
    ];
    $form['options']['preserve_access'] = [
      '#type' => 'checkbox',
      '#title' => 'Сохранить уже настроенные в Puls права доступа сотрудников (preserve_access)',
      '#description' => 'Рекомендуется при повторной заливке свежих данных из продакшена, чтобы не сбрасывать точечные правки в матрице доступа.',
      '#default_value' => 1,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['migrate'] = [
      '#type' => 'submit',
      '#value' => 'Выполнить миграцию / Обновить данные',
      '#button_type' => 'primary',
      '#submit' => ['::submitMigrate'],
    ];
    $form['actions']['verify'] = [
      '#type' => 'submit',
      '#value' => 'Запустить сверку контрольных сумм',
      '#submit' => ['::submitVerify'],
    ];

    if ($report = $form_state->get('verify_report')) {
      $rows = [];
      foreach ($report['checks'] as $item) {
        $rows[] = [
          $item['category'],
          $item['check'],
          $item['d7_value'],
          $item['d11_value'],
          $item['diff'],
          $item['passed'] ? 'OK' : 'ОШИБКА',
        ];
      }
      $form['verify_result'] = [
        '#type' => 'table',
        '#caption' => sprintf('Результаты сверки: пройдено %d, ошибок %d', $report['passed_count'], $report['failed_count']),
        '#header' => ['Блок', 'Проверка', 'D7', 'Puls', 'Разница', 'Статус'],
        '#rows' => $rows,
      ];
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {}

  /**
   * Обработчик кнопки запуска миграции (и при необходимости загрузки SQL-дампа).
   */
  public function submitMigrate(array &$form, FormStateInterface $form_state): void {
    try {
      $dumpPath = trim((string) $form_state->getValue('dump_path'));
      $override = $this->extractOverride($form_state);

      if ($dumpPath !== '') {
        $dumpRes = $this->dumpImporter->importDumpToDatabase(
          $dumpPath,
          $override['host'] ?? '127.127.126.5',
          (int) ($override['port'] ?? 3306),
          $override['database'] ?? 'dash_prod',
          $override['username'] ?? 'root',
          $override['password'] ?? '',
          TRUE
        );
        $override = $dumpRes;
        $this->messenger()->addStatus($this->t('Дамп загружен в БД @db за @sec с.', [
          '@db' => $dumpRes['database'],
          '@sec' => $dumpRes['elapsed_sec'],
        ]));
      }

      $legacy = $this->connectionFactory->getConnection('legacy', $override);
      $result = $this->runner->run($legacy, [
        'only' => (string) $form_state->getValue('only'),
        'preserve_access' => (bool) $form_state->getValue('preserve_access'),
      ]);
      $report = $this->verifier->verify($legacy);
      $form_state->set('verify_report', $report);
      $form_state->setRebuild(TRUE);

      $this->messenger()->addStatus($this->t('Миграция завершена за @sec с. Проверок пройдено: @ok, ошибок: @err.', [
        '@sec' => $result['elapsed_sec'],
        '@ok' => $report['passed_count'],
        '@err' => $report['failed_count'],
      ]));
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Ошибка миграции: @msg', ['@msg' => $e->getMessage()]));
    }
  }

  /**
   * Обработчик кнопки запуска только сверки контрольных сумм.
   */
  public function submitVerify(array &$form, FormStateInterface $form_state): void {
    try {
      $legacy = $this->connectionFactory->getConnection('legacy', $this->extractOverride($form_state));
      $report = $this->verifier->verify($legacy);
      $form_state->set('verify_report', $report);
      $form_state->setRebuild(TRUE);

      if ($report['all_passed']) {
        $this->messenger()->addStatus($this->t('Сверка пройдена без расхождений (@cnt проверок).', ['@cnt' => $report['passed_count']]));
      }
      else {
        $this->messenger()->addWarning($this->t('Найдены расхождения: @err из @total.', [
          '@err' => $report['failed_count'],
          '@total' => $report['passed_count'] + $report['failed_count'],
        ]));
      }
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Ошибка сверки: @msg', ['@msg' => $e->getMessage()]));
    }
  }

  /**
   * Извлекает переопределение параметров БД источника из состояния формы.
   *
   * @return array<string, string>
   */
  private function extractOverride(FormStateInterface $form_state): array {
    $map = [
      'db_host' => 'host',
      'db_port' => 'port',
      'db_name' => 'database',
      'db_user' => 'username',
      'db_pass' => 'password',
    ];
    $override = [];
    foreach ($map as $field => $key) {
      $val = trim((string) $form_state->getValue($field, ''));
      if ($val !== '') {
        $override[$key] = $val;
      }
    }
    return $override;
  }

}
