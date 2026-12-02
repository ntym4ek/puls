<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Section;

use Drupal\Core\Url;
use Drupal\puls_core\Section\SectionBuilderInterface;
use Drupal\puls_operations\Service\RegistrationsDataService;
use Drupal\puls_widgets\Note\ReportNoteRepository;
use Drupal\puls_widgets\Widget\DataSourceFormatter;
use Drupal\puls_widgets\Widget\WidgetCardBuilder;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Построитель раздела «Регистрации СЗР» (/d/registrations).
 */
final class RegistrationsSectionBuilder implements SectionBuilderInterface {

  public function __construct(
    private readonly RegistrationsDataService $registrationsDataService,
    private readonly WidgetCardBuilder $cardBuilder,
    private readonly ReportNoteRepository $noteRepository,
    private readonly RequestStack $requestStack,
  ) {}

  public function getSectionId(): string {
    return 'registrations';
  }

  public function build(array $context): array {
    $company = $context['company'] ?? NULL;
    $period = $context['period'];
    $widgets = $context['widgets'] ?? [];
    $companyId = $company ? (int) $company->id : 0;
    $year = (int) $period['year'];
    $month = (int) $period['month'];
    $periodDate = sprintf('%04d-%02d-01', $year, $month);

    $request = $this->requestStack->getCurrentRequest();
    $nomParam = $request ? (int) $request->query->get('nom_id', 0) : 0;

    $registry = $this->registrationsDataService->getRegistryData($nomParam > 0 ? $nomParam : NULL);
    $stats = $registry['stats'];
    $notes = $this->noteRepository->getNotesForSection(array_keys($widgets), $companyId, $periodDate);

    $build = [
      '#attached' => [
        'library' => [
          'puls_widgets/widgets',
          'puls_operations/debt_registry',
        ],
      ],
    ];

    if (isset($widgets['registrations.registry'])) {
      $build['kpis'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['grid', 'grid--4', 'puls-kpi-strip']],
        '#puls_widget_id' => 'registrations.registry',
        '#puls_widget_title' => 'KPI: ' . ($widgets['registrations.registry']['title'] ?? 'Регистрации СЗР'),
        'active' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Действующие свидетельства',
            'value' => (string) $stats['active_count'],
            'delta' => 'Продлений: ' . $stats['ext_count'] . ' • Расширений: ' . $stats['add_count'],
            'trend' => 'neutral',
          ],
        ],
        'red' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Критичные (< 4 лет / разрыв)',
            'value' => (string) $stats['red_count'],
            'delta' => 'Требует немедленной подачи',
            'trend' => $stats['red_count'] > 0 ? 'down' : 'neutral',
          ],
        ],
        'orange' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Внимание (< 5 лет / запас)',
            'value' => (string) $stats['orange_count'],
            'delta' => 'Порог 5 лет / перекрытие < 180 дн.',
            'trend' => 'neutral',
          ],
        ],
        'green' => [
          '#type' => 'component',
          '#component' => 'base11:stat-card',
          '#props' => [
            'label' => 'Есть продление',
            'value' => (string) $stats['green_count'],
            'delta' => 'Защищено новой регистрацией',
            'trend' => $stats['green_count'] > 0 ? 'up' : 'neutral',
          ],
        ],
      ];
    }

    $build['grid'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['grid', 'grid--1', 'puls-widgets-grid']],
    ];

    if (isset($widgets['registrations.registry'])) {
      $queryExport = [
        'company' => $company?->code,
        'month' => $month,
        'year' => $year,
      ];
      if ($nomParam > 0) {
        $queryExport['nom_id'] = $nomParam;
      }

      $build['grid']['registry'] = $this->cardBuilder->build([
        'widget' => $widgets['registrations.registry'],
        'company_id' => $companyId,
        'period' => $period,
        'subtitle' => 'Действующие свидетельства, продления и расширения культур по препаратам СЗР',
        'badge' => 'Всего: ' . ($stats['active_count'] + $stats['ext_count'] + $stats['add_count']),
        'data_source' => DataSourceFormatter::single('erp', 'Реестр свидетельств СЗР из 1С:ERP'),
        'table' => [
          '#theme' => 'puls_registrations_registry',
          '#registry' => $registry,
          '#company_code' => (string) ($company?->code ?? 'td'),
          '#month' => $month,
          '#year' => $year,
        ],
        'default_mode' => 'table',
        'allow_mode_switch' => FALSE,
        'note' => $notes['registrations.registry'] ?? NULL,
        'export_xlsx_url' => Url::fromRoute('puls_operations.registrations_export', [], ['query' => $queryExport])->toString(),
        'col_span' => 2,
      ]);
    }

    return $build;
  }

}
