<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_operations\Service\RegistrationsDataService;
use Drupal\puls_widgets\Export\SpreadsheetExporter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Контроллер выгрузки реестра регистраций СЗР в Excel (.xlsx).
 */
final class RegistrationsExportController extends ControllerBase {

  public function __construct(
    private readonly PulsAccessManager $accessManager,
    private readonly RegistrationsDataService $registrationsDataService,
    private readonly SpreadsheetExporter $exporter,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_core.access_manager'),
      $container->get('puls_operations.registrations_data'),
      $container->get('puls_widgets.spreadsheet_exporter'),
    );
  }

  public function access(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($this->accessManager->canAccessWidget($account, 'registrations.registry'))
      ->cachePerUser();
  }

  public function export(Request $request): Response {
    $nomId = (int) $request->query->get('nom_id', 0);
    $data = $this->registrationsDataService->getRegistryData($nomId > 0 ? $nomId : NULL);

    $mapRows = static fn(array $list, bool $withAlert): array => array_map(
      static fn(array $item): array => [
        'cells' => $withAlert ? [
          $item['noms_text'],
          $item['cert_number'],
          $item['reg_number'],
          $item['date_from'],
          $item['date_to'],
          $item['cultures_text'],
          $item['alert_text'],
        ] : [
          $item['noms_text'],
          $item['cert_number'],
          $item['reg_number'],
          $item['date_from'],
          $item['date_to'],
          $item['cultures_text'],
        ],
      ],
      $list
    );

    return $this->exporter->downloadXlsx('puls-registrations-' . date('Y-m-d') . '.xlsx', [
      [
        'title' => 'Действующие',
        'headers' => ['Препарат / Номенклатура', '№ свидетельства', 'Рег. номер', 'Начало', 'Окончание', 'Культуры', 'Статус / Предупреждение'],
        'rows' => $mapRows($data['active'], TRUE),
      ],
      [
        'title' => 'Продления и новые',
        'headers' => ['Препарат / Номенклатура', '№ свидетельства', 'Рег. номер', 'Начало', 'Окончание', 'Культуры'],
        'rows' => $mapRows($data['extensions'], FALSE),
      ],
      [
        'title' => 'Расширения',
        'headers' => ['Препарат / Номенклатура', '№ свидетельства', 'Рег. номер', 'Начало', 'Окончание', 'Культуры'],
        'rows' => $mapRows($data['additions'], FALSE),
      ],
    ]);
  }

}
