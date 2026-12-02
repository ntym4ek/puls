<?php

declare(strict_types=1);

namespace Drupal\puls_widgets\Widget;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_widgets\Manual\ManualMetricGridService;
use Drupal\puls_widgets\Note\ReportNoteRepository;

/**
 * Единый конструктор карточки BI-виджета для всех разделов портала.
 */
final class WidgetCardBuilder {

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly ReportNoteRepository $noteRepository,
    private readonly ManualMetricGridService $manualGridService,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * Формирует render-массив карточки виджета (#theme => puls_widget_card).
   *
   * @param array $options
   *   Параметры карточки:
   *   - widget: array (метаданные из WidgetRegistry)
   *   - company_id: int
   *   - period: array (результат PulsContextService::getActivePeriod())
   *   - subtitle: string|null
   *   - badge: string|null
   *   - data_source: array|null (метаданные источника данных из DataSourceFormatter)
   *   - chart_config: array|null
   *   - chart_height: string ('320px' по умолчанию)
   *   - table: array|null (render-массив таблицы)
   *   - default_mode: 'chart'|'table'
   *   - allow_mode_switch: bool (true по умолчанию при наличии и графика, и таблицы)
   *   - summary_strip: array|null (дополнительная сводная панель или контролы)
   *   - export_xlsx_url: string|null
   *   - export_png: bool
   *   - col_span: int (1, 2 или 3)
   */
  public function build(array $options): array {
    $widget = $options['widget'] ?? [];
    $widget_id = (string) ($options['widget_id'] ?? $widget['id'] ?? '');
    $title = (string) ($options['title'] ?? $widget['title'] ?? 'Виджет');
    $subtitle = $options['subtitle'] ?? NULL;
    $company_id = (int) ($options['company_id'] ?? 0);
    $period = $options['period'] ?? ['year' => (int) date('Y'), 'month' => (int) date('n')];
    $year = (int) ($period['year'] ?? date('Y'));
    $month = (int) ($period['month'] ?? date('n'));
    $period_date = sprintf('%04d-%02d-01', $year, $month);

    $chart_config = $options['chart_config'] ?? NULL;
    $table = $options['table'] ?? NULL;
    $has_chart = is_array($chart_config) && $chart_config !== [];
    $has_table = is_array($table) && $table !== [];

    $default_mode = (string) ($options['default_mode'] ?? ($has_chart ? 'chart' : 'table'));
    if ($default_mode === 'chart' && !$has_chart && $has_table) {
      $default_mode = 'table';
    }
    if ($default_mode === 'table' && !$has_table && $has_chart) {
      $default_mode = 'chart';
    }

    $allow_mode_switch = ($options['allow_mode_switch'] ?? TRUE) && $has_chart && $has_table;

    $account = $this->currentUser->getAccount();
    $can_access_ctx = $widget_id !== ''
      && $company_id > 0
      && $this->accessManager->canAccessCompany($account, $company_id)
      && $this->accessManager->canAccessWidget($account, $widget_id);
    $can_edit_note = $can_access_ctx && $account->hasPermission('edit puls manual data');
    $can_edit_manual = $can_access_ctx && $this->accessManager->canEditWidget($account, $widget_id, $company_id);
    $favorites = $this->accessManager->getUserFavorites($account);
    $is_favorite = $widget_id !== '' && in_array($widget_id, $favorites, TRUE);

    $note = $options['note'] ?? (($widget_id !== '' && $company_id > 0)
      ? $this->noteRepository->getNote($widget_id, $company_id, $period_date)
      : NULL);

    $has_manual = $can_edit_manual
      && $this->manualGridService->hasSchema($widget_id, $company_id, $year, $month);

    $chart_id = 'puls-chart-' . Html::getUniqueId(str_replace('.', '-', $widget_id ?: 'item'));

    return [
      '#theme' => 'puls_widget_card',
      '#widget_id' => $widget_id,
      '#title' => $title,
      '#subtitle' => $subtitle,
      '#badge' => $options['badge'] ?? NULL,
      '#data_source' => $options['data_source'] ?? NULL,
      '#company_id' => $company_id,
      '#period_date' => $period_date,
      '#year' => $year,
      '#month' => $month,
      '#chart_id' => $chart_id,
      '#chart_config_json' => $has_chart ? Json::encode($chart_config) : '',
      '#chart_height' => (string) ($options['chart_height'] ?? '320px'),
      '#table' => $table,
      '#summary_strip' => $options['summary_strip'] ?? NULL,
      '#has_chart' => $has_chart,
      '#has_table' => $has_table,
      '#default_mode' => $default_mode,
      '#allow_mode_switch' => $allow_mode_switch,
      '#is_favorite' => $is_favorite,
      '#can_edit' => $can_edit_note,
      '#has_manual' => $has_manual,
      '#note_html' => $note ? $note->summary_html : '',
      '#note_updated' => $note ? date('d.m.Y H:i', (int) $note->updated_at) : '',
      '#note_author' => $note ? (string) ($note->author_name ?? '') : '',
      '#export_xlsx_url' => $options['export_xlsx_url'] ?? NULL,
      '#export_png' => (bool) ($options['export_png'] ?? $has_chart),
      '#col_span' => (int) ($options['col_span'] ?? 1),
      '#attached' => [
        'library' => [
          'puls_widgets/widgets',
        ],
      ],
    ];
  }

}
