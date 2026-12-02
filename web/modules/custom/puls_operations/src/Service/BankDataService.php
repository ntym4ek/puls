<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Service;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис агрегации банковских выписок, кассы и депозитов">
// Назначение: формирует дневной срез остатков и движений денежных средств из таблицы puls_bank_doc
// в разрезе организаций и типов счетов (2=Банк, 3=Депозиты, 1=Касса), а также возвращает список
// первичных платёжных документов дня для раскрытия в 3-уровневом TreeGrid.
//</editor-fold>

/**
 * Сервис данных раздела «Банковские выписки» (/d/bank).
 */
final class BankDataService {

  public const TYPE_CASH = 1;
  public const TYPE_BANK = 2;
  public const TYPE_DEPOSIT = 3;

  public const TYPE_LABELS = [
    self::TYPE_BANK => 'Банк',
    self::TYPE_DEPOSIT => 'Депозиты',
    self::TYPE_CASH => 'Касса',
  ];

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * Возвращает последнюю доступную дату выписок в БД.
   */
  public function getLatestDate(): string {
    $max = (string) ($this->database->query('SELECT MAX(doc_date) FROM {puls_bank_doc}')->fetchField() ?: '');
    return $max !== '' ? $max : gmdate('Y-m-d', time() - 86400);
  }

  /**
   * Находит соседние (предыдущую и следующую) доступные даты в puls_bank_doc.
   *
   * @return array{prev: ?string, next: ?string}
   */
  public function getAdjacentDates(string $date): array {
    $prev = $this->database->query(
      'SELECT MAX(doc_date) FROM {puls_bank_doc} WHERE doc_date < :d',
      [':d' => $date]
    )->fetchField();
    $next = $this->database->query(
      'SELECT MIN(doc_date) FROM {puls_bank_doc} WHERE doc_date > :d',
      [':d' => $date]
    )->fetchField();

    return [
      'prev' => $prev ? (string) $prev : NULL,
      'next' => $next ? (string) $next : NULL,
    ];
  }

  /**
   * Формирует дневную иерархию выписок и итоговые KPI холдинга на дату.
   *
   * @return array<string, mixed>
   */
  public function getDailyReport(string $date): array {
    $rows = $this->database->query(
      'SELECT b.id, b.company_name, b.company_id, b.doc_type, b.doc_date, b.doc_timestamp, b.is_balance, b.income, b.outcome, b.agent, b.purpose,
              c.name AS canonical_company_name
       FROM {puls_bank_doc} b
       LEFT JOIN {puls_company} c ON c.id = b.company_id
       WHERE b.doc_date = :d
       ORDER BY COALESCE(c.sort_order, 9999) ASC, COALESCE(c.name, b.company_name) ASC, b.doc_type ASC, b.is_balance DESC, b.doc_timestamp ASC, b.id ASC',
      [':d' => $date]
    )->fetchAll();

    $companies = [];
    $holding = [
      'start' => 0.0,
      'income' => 0.0,
      'outcome' => 0.0,
      'end' => 0.0,
      'docs_count' => 0,
    ];

    foreach ($rows as $row) {
      $cid = (int) ($row->company_id ?? 0);
      $compName = trim((string) ($row->canonical_company_name ?? ''));
      if ($compName === '') {
        $compName = trim((string) $row->company_name);
      }
      if ($compName === '') {
        $compName = 'Прочие организации';
      }
      $groupKey = $cid > 0 ? 'id:' . $cid : 'name:' . $compName;

      if (!isset($companies[$groupKey])) {
        $companies[$groupKey] = [
          'row_id' => $cid > 0 ? 'bc-c' . $cid : 'bc-' . md5($compName),
          'name' => $compName,
          'start' => 0.0,
          'income' => 0.0,
          'outcome' => 0.0,
          'end' => 0.0,
          'docs_count' => 0,
          'accounts' => [],
        ];
      }

      $type = (int) $row->doc_type;
      if (!isset(self::TYPE_LABELS[$type])) {
        $type = self::TYPE_BANK;
      }

      if (!isset($companies[$groupKey]['accounts'][$type])) {
        $companies[$groupKey]['accounts'][$type] = [
          'row_id' => $companies[$groupKey]['row_id'] . '-t' . $type,
          'parent_id' => $companies[$groupKey]['row_id'],
          'type' => $type,
          'type_code' => match ($type) {
            self::TYPE_CASH => 'cash',
            self::TYPE_DEPOSIT => 'deposit',
            default => 'bank',
          },
          'label' => self::TYPE_LABELS[$type],
          'start' => 0.0,
          'income' => 0.0,
          'outcome' => 0.0,
          'end' => 0.0,
          'docs' => [],
        ];
      }

      $income = (float) $row->income;
      $outcome = (float) $row->outcome;

      if ((int) $row->is_balance === 1) {
        // В записях баланса (purpose = 'balance') income = остаток на начало, outcome = на конец дня.
        $companies[$groupKey]['accounts'][$type]['start'] += $income;
        $companies[$groupKey]['accounts'][$type]['end'] += $outcome;
        $companies[$groupKey]['start'] += $income;
        $companies[$groupKey]['end'] += $outcome;
        $holding['start'] += $income;
        $holding['end'] += $outcome;
      }
      else {
        $companies[$groupKey]['accounts'][$type]['income'] += $income;
        $companies[$groupKey]['accounts'][$type]['outcome'] += $outcome;
        $companies[$groupKey]['income'] += $income;
        $companies[$groupKey]['outcome'] += $outcome;
        $companies[$groupKey]['docs_count']++;
        $holding['income'] += $income;
        $holding['outcome'] += $outcome;
        $holding['docs_count']++;

        $ts = (int) $row->doc_timestamp;
        $companies[$groupKey]['accounts'][$type]['docs'][] = [
          'row_id' => 'bd-' . (int) $row->id,
          'parent_id' => $companies[$groupKey]['accounts'][$type]['row_id'],
          'type_code' => $companies[$groupKey]['accounts'][$type]['type_code'],
          'time' => $ts > 0 ? gmdate('H:i', $ts) : '—',
          'agent' => trim((string) $row->agent),
          'purpose' => trim((string) ($row->purpose ?? '')),
          'income' => $income,
          'outcome' => $outcome,
        ];
      }
    }

    // Упорядочиваем типы счетов (Банк -> Депозиты -> Касса) и скрываем пустые депозиты.
    $orderedCompanies = [];
    foreach ($companies as $comp) {
      $orderedAccounts = [];
      foreach ([self::TYPE_BANK, self::TYPE_DEPOSIT, self::TYPE_CASH] as $typeKey) {
        if (!isset($comp['accounts'][$typeKey])) {
          continue;
        }
        $acc = $comp['accounts'][$typeKey];
        if ($typeKey === self::TYPE_DEPOSIT
          && abs($acc['start']) < 0.005
          && abs($acc['income']) < 0.005
          && abs($acc['outcome']) < 0.005
          && abs($acc['end']) < 0.005
          && $acc['docs'] === []
        ) {
          continue;
        }
        $orderedAccounts[] = $acc;
      }
      $comp['accounts'] = $orderedAccounts;
      $orderedCompanies[] = $comp;
    }

    return [
      'date' => $date,
      'date_formatted' => date('d.m.Y', strtotime($date)),
      'adjacent' => $this->getAdjacentDates($date),
      'holding' => $holding,
      'companies' => $orderedCompanies,
    ];
  }

}
