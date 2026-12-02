<?php

declare(strict_types=1);

namespace Drupal\puls_import\Service;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: обработчик специализированных реестров (вторая очередь 1С)">
// Назначение: обновляет 5 специализированных плоских реестров без entity-накладных расходов:
// 1) puls_debt_realization (чистый лист по компании);
// 2) puls_bank_doc (чистый лист по организации и дате, включая остатки кассы/банка/депозитов);
// 3) puls_remains (чистый лист по диапазону дат среза остатков ТД);
// 4) puls_analog_price + puls_currency_rate (мониторинг цен КНР и истории курсов валют);
// 5) puls_registration + связи с номенклатурой и культурами (реестр регистраций СЗР).
//</editor-fold>

/**
 * Обработчик специализированных операционных реестров 1С-импорта.
 */
final class RegistryImportHandler {

  public function __construct(
    private readonly Connection $database,
    private readonly ImportDataHelper $helper,
  ) {}

  /**
   * Импорт дебиторки по УПД (scrum_debt_realization_*.json -> puls_debt_realization).
   *
   * @param array<string, mixed> $payload
   */
  public function importDebtRealization(array $payload): int {
    $company = $this->helper->resolveCompanyByInn((string) ($payload['company_inn'] ?? ''));
    $items = $payload['load'] ?? [];
    if (!$company || !is_array($items) || $items === []) {
      throw new \RuntimeException('Отсутствует компания или массив load для импорта дебиторки по УПД.');
    }

    $companyId = (int) $company->id;
    $now = time();
    $rows = [];
    foreach ($items as $item) {
      $clientId = !empty($item['client_id'])
        ? $this->helper->resolveOrCreateClientId(
          $companyId,
          (string) $item['client_id'],
          (string) ($item['client_name'] ?? ''),
          'erp',
          TRUE,
          (string) ($item['client_inn'] ?? ''),
        )
        : 0;
      $doc1cId = trim((string) ($item['doc_id'] ?? ($item['doc_1c_id'] ?? '')));

      $rows[] = [
        'company_id' => $companyId,
        'client_id' => $clientId,
        'contract_num' => mb_substr(trim((string) ($item['contract_num'] ?? '')), 0, 128),
        'contract_date' => $this->helper->parseDate($item['contract_date'] ?? NULL),
        'order_num' => mb_substr(trim((string) ($item['order_num'] ?? '')), 0, 128),
        'order_date' => $this->helper->parseDate($item['order_date'] ?? NULL),
        'doc_1c_id' => mb_substr($doc1cId, 0, 64),
        'doc_num' => mb_substr(trim((string) ($item['doc_num'] ?? '')), 0, 128),
        'doc_date' => $this->helper->parseDate($item['doc_date'] ?? NULL),
        'due_date' => $this->helper->parseDate($item['due_date'] ?? NULL),
        'doc_amount' => number_format($this->helper->parseNumber($item['doc_amount'] ?? 0), 2, '.', ''),
        'debt_amount' => number_format($this->helper->parseNumber($item['debt_amount'] ?? 0), 2, '.', ''),
        'in_legal' => !empty($item['in_legal']) ? 1 : 0,
        'imported_at' => $now,
      ];
    }

    $this->database->delete('puls_debt_realization')
      ->condition('company_id', $companyId)
      ->execute();

    $this->insertBatch('puls_debt_realization', array_keys($rows[0]), $rows);
    return count($rows);
  }

  /**
   * Импорт банковских выписок, кассы и депозитов (scrum_fn_bank_doc_*.json -> puls_bank_doc).
   *
   * @param array<string, mixed> $payload
   */
  public function importBankDocs(array $payload): int {
    $docDate = $this->helper->parseDate($payload['date'] ?? '');
    $companyName = trim((string) ($payload['company'] ?? ''));
    $inn = trim((string) ($payload['inn'] ?? ($payload['company_inn'] ?? '')));

    $company = $inn !== '' ? $this->helper->resolveCompanyByInn($inn) : NULL;
    if ($company === NULL && $companyName !== '') {
      $company = $this->helper->resolveCompanyByName($companyName);
    }

    if (!$docDate || ($company === NULL && $companyName === '')) {
      throw new \RuntimeException('Отсутствует дата или реквизиты организации (ИНН/наименование) для банковской выписки.');
    }

    $baseTs = $this->helper->parseDateTimeTs($payload['date'] ?? '');
    $rawCompanyShort = mb_substr($companyName, 0, 191);
    $companyId = $company ? (int) $company->id : 0;
    $companyShort = $company ? mb_substr((string) $company->name, 0, 191) : $rawCompanyShort;

    $rows = [];
    // Стартовые и конечные остатки: 1=касса, 2=банк, 3=депозиты.
    foreach ([1 => 'cash', 2 => 'bank', 3 => 'bankd'] as $docType => $key) {
      if (isset($payload[$key]) && is_array($payload[$key])) {
        $rows[] = [
          'company_name' => $companyShort,
          'company_id' => $companyId,
          'doc_type' => $docType,
          'doc_date' => $docDate,
          'doc_timestamp' => $baseTs,
          'is_balance' => 1,
          'income' => number_format($this->helper->parseNumber($payload[$key][0] ?? 0), 2, '.', ''),
          'outcome' => number_format($this->helper->parseNumber($payload[$key][1] ?? 0), 2, '.', ''),
          'agent' => '',
          'purpose' => 'balance',
        ];
      }
    }

    foreach ($payload['load'] ?? [] as $doc) {
      $ts = $this->helper->parseDateTimeTs($doc['datetime'] ?? '');
      $dt = $ts > 0 ? gmdate('Y-m-d', $ts) : $docDate;
      $purpose = (string) ($doc['purpose'] ?? '');

      $rows[] = [
        'company_name' => $companyShort,
        'company_id' => $companyId,
        'doc_type' => (int) ($doc['type'] ?? 2),
        'doc_date' => $dt,
        'doc_timestamp' => $ts > 0 ? $ts : $baseTs,
        'is_balance' => in_array(trim($purpose), ['balance', 'balance2'], TRUE) ? 1 : 0,
        'income' => number_format($this->helper->parseNumber($doc['income'] ?? 0), 2, '.', ''),
        'outcome' => number_format($this->helper->parseNumber($doc['outcome'] ?? 0), 2, '.', ''),
        'agent' => mb_substr(trim((string) ($doc['agent'] ?? '')), 0, 255),
        'purpose' => $purpose,
      ];
    }

    if ($companyId > 0) {
      $this->database->delete('puls_bank_doc')
        ->condition('doc_date', $docDate)
        ->condition('company_id', $companyId)
        ->execute();
      if ($rawCompanyShort !== '') {
        $this->database->delete('puls_bank_doc')
          ->condition('doc_date', $docDate)
          ->condition('company_id', 0)
          ->condition('company_name', $rawCompanyShort)
          ->execute();
      }
    }
    else {
      $this->database->delete('puls_bank_doc')
        ->condition('doc_date', $docDate)
        ->condition('company_name', $companyShort)
        ->execute();
    }

    if ($rows !== []) {
      $this->insertBatch('puls_bank_doc', array_keys($rows[0]), $rows);
    }

    return count($rows);
  }

  /**
   * Импорт партионных складских остатков ТД (scrum_td_remains_*.json -> puls_remains).
   *
   * @param array<string, mixed> $payload
   */
  public function importRemains(array $payload): int {
    $startDate = $this->helper->parseDate($payload['start_date'] ?? '');
    $endDate = $this->helper->parseDate($payload['end_date'] ?? '');
    $td = $this->helper->resolveCompanyByInn(ImportDataHelper::INN_TD);
    $items = $payload['load'] ?? [];
    if (!$startDate || !$endDate || !$td || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверный формат файла партионных остатков ТД.');
    }

    $tdId = (int) $td->id;
    $rows = [];
    foreach ($items as $item) {
      $recDate = $this->helper->parseDate($item['date'] ?? '');
      $whId = !empty($item['storage_id'])
        ? $this->helper->resolveOrCreateWarehouseId((string) $item['storage_id'], $tdId)
        : 0;
      $nomId = !empty($item['nom_id'])
        ? $this->helper->resolveOrCreateNomenclatureId($tdId, (string) $item['nom_id'])
        : 0;
      if (!$recDate || $whId <= 0 || $nomId <= 0) {
        continue;
      }

      $rows[] = [
        'company_id' => $tdId,
        'record_date' => $recDate,
        'exp_date' => $this->helper->sanitizeExpDate($this->helper->parseDate($item['expiration_date'] ?? NULL)),
        'warehouse_id' => $whId,
        'nom_id' => $nomId,
        'quantity' => number_format($this->helper->parseNumber($item['quantity'] ?? 0), 4, '.', ''),
        'price' => number_format($this->helper->parseNumber($item['price'] ?? 0), 2, '.', ''),
      ];
    }

    if ($rows === []) {
      throw new \RuntimeException('Не найдено валидных строк остатков ТД.');
    }

    // В puls_remains храним только актуальный срез остатков на последнюю дату.
    $maxDate = max(array_column($rows, 'record_date'));
    $existingMax = (string) ($this->database->query(
      'SELECT MAX(record_date) FROM {puls_remains} WHERE company_id = :td',
      [':td' => $tdId]
    )->fetchField() ?: '');
    if ($existingMax !== '' && $maxDate < $existingMax) {
      return 0;
    }

    $latestRows = array_values(array_filter(
      $rows,
      static fn(array $row): bool => $row['record_date'] === $maxDate,
    ));

    $this->database->delete('puls_remains')
      ->condition('company_id', $tdId)
      ->execute();

    $this->insertBatch('puls_remains', array_keys($latestRows[0]), $latestRows);
    return count($latestRows);
  }

  /**
   * Импорт цен КНР и курсов валют (scrum_td_manufacturers_*.json -> puls_analog_price + puls_currency_rate).
   *
   * @param array<string, mixed> $payload
   */
  public function importAnalogPrices(array $payload): int {
    $processed = 0;

    // 1. История курсов валют.
    foreach ($payload['currencies'] ?? [] as $currGroup) {
      $rateDate = $this->helper->parseDate($currGroup['date'] ?? '');
      if (!$rateDate) {
        continue;
      }
      foreach ($currGroup['load'] ?? [] as $currItem) {
        $currId = $this->helper->resolveOrCreateCurrencyId(
          (string) ($currItem['code'] ?? ''),
          (string) ($currItem['name'] ?? '')
        );
        if ($currId <= 0) {
          continue;
        }

        $rate = number_format($this->helper->parseNumber($currItem['rate'] ?? 0), 6, '.', '');
        $this->database->merge('puls_currency_rate')
          ->keys([
            'rate_date' => $rateDate,
            'currency_id' => $currId,
          ])
          ->fields(['rate' => $rate])
          ->execute();
        $processed++;
      }
    }

    // 2. Удаление документов цен.
    foreach ($payload['delete'] ?? [] as $delItem) {
      $docId = trim((string) ($delItem['doc_id'] ?? ''));
      if ($docId !== '') {
        $this->database->delete('puls_analog_price')
          ->condition('doc_1c_id', $docId)
          ->execute();
      }
    }

    // 3. Цены производителей.
    $td = $this->helper->resolveCompanyByInn(ImportDataHelper::INN_TD);
    $tdId = $td ? (int) $td->id : 0;

    $byDoc = [];
    foreach ($payload['load'] ?? [] as $item) {
      $docId = trim((string) ($item['doc_id'] ?? ''));
      $nomExt = trim((string) ($item['nom_id'] ?? ''));
      if ($docId === '' || $nomExt === '') {
        continue;
      }
      $byDoc[$docId][$nomExt] = $item;
    }

    foreach ($byDoc as $docId => $docItems) {
      $this->database->delete('puls_analog_price')
        ->condition('doc_1c_id', mb_substr($docId, 0, 64))
        ->execute();

      $rows = [];
      foreach ($docItems as $item) {
        $nomId = $tdId > 0
          ? $this->helper->resolveOrCreateNomenclatureId($tdId, (string) $item['nom_id'])
          : 0;
        $recDate = $this->helper->parseDate($item['date'] ?? '');
        if ($nomId <= 0 || !$recDate) {
          continue;
        }

        $rows[] = [
          'doc_1c_id' => mb_substr($docId, 0, 64),
          'record_date' => $recDate,
          'nom_id' => $nomId,
          'manufacturer' => mb_substr(trim((string) ($item['manufacturer'] ?? '')), 0, 255),
          'price' => number_format($this->helper->parseNumber($item['price'] ?? 0), 4, '.', ''),
          'delivery_china' => number_format($this->helper->parseNumber($item['delivery_china'] ?? 0), 4, '.', ''),
          'customs_tax' => number_format($this->helper->parseNumber($item['customs_tax'] ?? 0), 4, '.', ''),
          'delivery_russia' => number_format($this->helper->parseNumber($item['delivery_russia'] ?? 0), 4, '.', ''),
        ];
      }
      if ($rows !== []) {
        $this->insertBatch('puls_analog_price', array_keys($rows[0]), $rows);
        $processed += count($rows);
      }
    }

    if ($processed === 0) {
      throw new \RuntimeException('В файле цен КНР не найдено записей для импорта.');
    }

    return $processed;
  }

  /**
   * Импорт реестра регистраций СЗР (scrum_td_registrations_*.json -> puls_registration*).
   *
   * @param array<string, mixed> $payload
   */
  public function importRegistrations(array $payload): int {
    $items = $payload['load'] ?? [];
    $td = $this->helper->resolveCompanyByInn(ImportDataHelper::INN_TD);
    if (!$td || !is_array($items) || $items === []) {
      throw new \RuntimeException('Неверный формат файла регистраций СЗР.');
    }

    $tdId = (int) $td->id;
    $processed = 0;
    $pendingBaseLinks = [];

    foreach ($items as $item) {
      $extId = trim((string) ($item['id'] ?? ''));
      if ($extId === '') {
        continue;
      }

      // Преобразуем артикулы номенклатуры.
      $nomIds = [];
      foreach (explode(',', (string) ($item['art'] ?? '')) as $art) {
        $artClean = trim($art);
        if ($artClean === '') {
          continue;
        }
        $nomId = $this->helper->resolveOrCreateNomenclatureId($tdId, '', $artClean, '', 'erp', FALSE);
        if ($nomId > 0) {
          $nomIds[] = $nomId;
        }
      }
      if ($nomIds === []) {
        continue;
      }

      $cultureIds = [];
      foreach (explode(',', (string) ($item['cultures'] ?? '')) as $cultExt) {
        $cultClean = trim($cultExt);
        if ($cultClean === '') {
          continue;
        }
        $cultId = $this->helper->resolveOrCreateCultureId($cultClean);
        if ($cultId > 0) {
          $cultureIds[] = $cultId;
        }
      }

      $regTypeRaw = strtolower(trim((string) ($item['type'] ?? '0')));
      $regType = match ($regTypeRaw) {
        '1', 'ext' => 'ext',
        '2', 'add' => 'add',
        default => 'base',
      };

      $existingId = $this->database->select('puls_registration', 'r')
        ->fields('r', ['id'])
        ->condition('external_id', $extId)
        ->range(0, 1)
        ->execute()
        ->fetchField();

      $record = [
        'external_id' => mb_substr($extId, 0, 64),
        'base_reg_id' => 0,
        'reg_type' => $regType,
        'cert_number' => mb_substr(trim((string) ($item['cert_num'] ?? '')), 0, 128),
        'reg_number' => mb_substr(trim((string) ($item['reg_num'] ?? '')), 0, 128),
        'date_from' => $this->helper->parseDate($item['date_from'] ?? NULL),
        'date_to' => $this->helper->parseDate($item['date_to'] ?? NULL),
        'status' => !empty($item['status']) ? 1 : 0,
      ];

      if ($existingId) {
        $regId = (int) $existingId;
        $this->database->update('puls_registration')
          ->fields($record)
          ->condition('id', $regId)
          ->execute();
      }
      else {
        $record['legacy_id'] = 0;
        $regId = (int) $this->database->insert('puls_registration')
          ->fields($record)
          ->execute();
      }

      $baseExt = trim((string) ($item['base_id'] ?? ''));
      if ($baseExt !== '') {
        $pendingBaseLinks[$regId] = $baseExt;
      }

      // Перезаписываем связи М:М.
      $this->database->delete('puls_registration_nom')->condition('reg_id', $regId)->execute();
      foreach (array_unique($nomIds) as $nid) {
        $this->database->insert('puls_registration_nom')
          ->fields(['reg_id' => $regId, 'nom_id' => $nid])
          ->execute();
      }

      $this->database->delete('puls_registration_culture')->condition('reg_id', $regId)->execute();
      foreach (array_unique($cultureIds) as $cid) {
        $this->database->insert('puls_registration_culture')
          ->fields(['reg_id' => $regId, 'culture_id' => $cid])
          ->execute();
      }

      $processed++;
    }

    // Второй проход: привязка base_reg_id для продлений/расширений.
    if ($pendingBaseLinks !== []) {
      $extToId = $this->database->select('puls_registration', 'r')
        ->fields('r', ['external_id', 'id'])
        ->condition('external_id', array_values(array_unique($pendingBaseLinks)), 'IN')
        ->execute()
        ->fetchAllKeyed();

      foreach ($pendingBaseLinks as $regId => $baseExt) {
        if (isset($extToId[$baseExt])) {
          $this->database->update('puls_registration')
            ->fields(['base_reg_id' => (int) $extToId[$baseExt]])
            ->condition('id', $regId)
            ->execute();
        }
      }
    }

    return $processed;
  }

  /**
   * Пакетная вставка строк по чанкам.
   *
   * @param array<int, string> $fields
   * @param array<int, array<string, mixed>> $rows
   */
  private function insertBatch(string $table, array $fields, array $rows): void {
    foreach (array_chunk($rows, 1000) as $chunk) {
      $insert = $this->database->insert($table)->fields($fields);
      foreach ($chunk as $row) {
        $insert->values($row);
      }
      $insert->execute();
    }
  }

}
