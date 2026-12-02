<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Хуки модуля puls_operations (шаблон TreeGrid-реестра и схемы ручного ввода из Excel).
 */
class PulsOperationsHooks {

  /**
   * Регистрирует шаблон 3-уровневого TreeGrid реестра реализаций ДЗ.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'puls_debt_registry' => [
        'variables' => [
          'registry' => [],
          'is_group' => FALSE,
          'period_label' => '',
          'tree_key' => 'debt-registry',
        ],
      ],
      'puls_bank_registry' => [
        'variables' => [
          'report' => [],
          'company_code' => 'gk',
          'month' => 0,
          'year' => 0,
          'prev_url' => '',
          'next_url' => '',
          'tree_key' => 'bank-registry',
        ],
      ],
      'puls_inventory_registry' => [
        'variables' => [
          'mode' => 'critical',
          'brief' => [],
          'report' => [],
          'tree_key' => 'inventory-critical',
        ],
      ],
      'puls_procurement_prices' => [
        'variables' => [
          'analysis' => [],
          'company_code' => 'td',
          'month' => 0,
          'year' => 0,
        ],
      ],
      'puls_registrations_registry' => [
        'variables' => [
          'registry' => [],
          'company_code' => 'td',
          'month' => 0,
          'year' => 0,
        ],
      ],
      'puls_screens_hub' => [
        'variables' => [
          'screens' => [],
          'stats' => [],
          'pair_form' => [],
          'direct_form' => [],
          'generated_url' => '',
          'tokens' => [],
          'tv_url' => '',
        ],
      ],
      'puls_tv_pair' => [
        'variables' => [
          'pin' => '',
          'device_id' => '',
          'poll_url' => '',
        ],
      ],
      'puls_screen_prod' => [
        'variables' => [
          'screen' => [],
          'data' => [],
          'data_url' => '',
          'hub_url' => '',
        ],
      ],
      'puls_screen_sm' => [
        'variables' => [
          'screen' => [],
          'data' => [],
          'hub_url' => '',
        ],
      ],
      'puls_kiosk_denied' => [
        'variables' => [
          'screen' => [],
          'tv_url' => '',
        ],
      ],
    ];
  }

  /**
   * Реализует hook_puls_manual_schemas_alter() для модального редактора Excel.
   */
  #[Hook('puls_manual_schemas_alter')]
  public function pulsManualSchemasAlter(array &$schemas, array $context): void {
    $widget_id = (string) ($context['widget_id'] ?? '');
    $company_id = (int) ($context['company_id'] ?? 0);
    $year = (int) ($context['year'] ?? date('Y'));

    if ($widget_id !== 'debt.credits_13pts' || $company_id <= 0) {
      return;
    }

    /** @var \Drupal\puls_storage\Repository\CompanyRepository $company_repo */
    $company_repo = \Drupal::service('puls_storage.company_repository');
    $company = $company_repo->getById($company_id);
    if (!$company || (string) $company->code !== 'td') {
      return;
    }

    /** @var \Drupal\puls_operations\Service\DebtDataService $debt_service */
    $debt_service = \Drupal::service('puls_operations.debt_data');
    $pts = $debt_service->buildCredits13PtsBlock([$company_id], $year);

    $rows = [];
    foreach ($pts['rows'] as $item) {
      $rows[] = [
        'row_key' => $item['date'],
        'label' => $item['label'],
        'period_date' => $item['date'],
        'metric_code' => 'debt.credit',
        'source_system' => 'manual',
        'dimension_type' => 'debt_category',
        'dimension_id' => 1,
        'sub_key' => '',
        'values' => [
          'plan' => $item['plan'],
          'fact' => $item['fact'],
        ],
      ];
    }

    $schemas['debt.credits_13pts'] = [
      'title' => sprintf('Лимиты банковских кредитов (%s, %d год)', $company->short_name, $year),
      'instructions' => 'Введите суммы в рублях или вставьте столбец из Excel (Ctrl+C → Ctrl+V) начиная с нужной даты. Точка 31.12 автоматически сопоставляется с фактом на 01.01 следующего года.',
      'unit_label' => '₽',
      'scale_factor' => 1.0,
      'columns' => [
        [
          'key' => 'plan',
          'label' => 'План (лимит), ₽',
          'type' => 'money',
          'record_type' => 'plan',
          'editable' => TRUE,
        ],
        [
          'key' => 'fact',
          'label' => 'Факт (справка), ₽',
          'type' => 'money',
          'record_type' => 'fact',
          'editable' => FALSE,
        ],
      ],
      'rows' => $rows,
    ];
  }

}
