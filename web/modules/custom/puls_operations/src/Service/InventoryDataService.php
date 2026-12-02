<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Service;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис складских остатков и контроля сроков годности ТД">
// Назначение: формирует две витрины для раздела /d/inventory:
// 1) динамику остатков готовой продукции и сырья (metric_code = 'inventory.remains_brief');
// 2) партионные складские остатки ТД (puls_remains) с классификацией сроков годности
//    (просрочено, <= 90 дней, <= 180 дней, норма) и группировкой Склад -> Партия.
//</editor-fold>

/**
 * Сервис данных раздела «Склад и запасы» (/d/inventory).
 */
final class InventoryDataService {

  public const WARN_RED_DAYS = 90;
  public const WARN_ORANGE_DAYS = 180;

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * Возвращает динамику кратких остатков за 12 месяцев (puls_kpi_metric).
   *
   * @param array<int, int> $companyIds
   *
   * @return array<string, mixed>
   */
  public function getRemainsBriefBlock(array $companyIds, int $year, int $month): array {
    $endTs = gmmktime(0, 0, 0, $month, 1, $year);
    $startTs = gmmktime(0, 0, 0, $month - 11, 1, $year);
    $dFrom = gmdate('Y-m-01', $startTs);
    $dTo = gmdate('Y-m-01', $endTs);

    $query = $this->database->select('puls_kpi_metric', 'm')
      ->fields('m', ['period_date', 'sub_key', 'value_money'])
      ->condition('metric_code', 'inventory.remains_brief')
      ->condition('period_date', $dFrom, '>=')
      ->condition('period_date', $dTo, '<=');
    if ($companyIds !== []) {
      $query->condition('company_id', $companyIds, 'IN');
    }

    $rows = $query->execute()->fetchAll();
    if ($rows === []) {
      return ['has_data' => FALSE, 'labels' => [], 'series' => [], 'table_rows' => []];
    }

    $months = [];
    for ($i = 0; $i < 12; $i++) {
      $dt = gmdate('Y-m-01', gmmktime(0, 0, 0, $month - 11 + $i, 1, $year));
      $months[$dt] = date('m.Y', strtotime($dt));
    }

    $byCat = [];
    foreach ($rows as $row) {
      $cat = trim((string) ($row->sub_key ?: 'Прочее'));
      $dt = (string) $row->period_date;
      $val = ((float) $row->value_money) / 1_000_000;
      $byCat[$cat][$dt] = ($byCat[$cat][$dt] ?? 0.0) + $val;
    }

    $series = [];
    $tableRows = [];
    foreach ($byCat as $cat => $map) {
      $data = [];
      foreach (array_keys($months) as $dt) {
        $data[] = round($map[$dt] ?? 0.0, 2);
      }
      $series[] = [
        'name' => $cat,
        'type' => 'bar',
        'stack' => 'remains',
        'data' => $data,
      ];
      $lastVal = end($data) ?: 0.0;
      $tableRows[] = [
        'category' => $cat,
        'latest' => $lastVal,
        'months' => $data,
      ];
    }

    return [
      'has_data' => TRUE,
      'labels' => array_values($months),
      'series' => $series,
      'table_rows' => $tableRows,
    ];
  }

  /**
   * Возвращает последний срез партионных остатков ТД с разбивкой по срокам годности.
   *
   * @return array<string, mixed>
   */
  public function getCriticalRemainsReport(): array {
    $latestDate = (string) ($this->database->query('SELECT MAX(record_date) FROM {puls_remains}')->fetchField() ?: '');
    if ($latestDate === '') {
      return [
        'has_data' => FALSE,
        'snapshot_date' => '',
        'snapshot_formatted' => '',
        'totals' => [
          'total_qty' => 0.0,
          'expired_qty' => 0.0,
          'lt90_qty' => 0.0,
          'lt180_qty' => 0.0,
          'ok_qty' => 0.0,
          'expired_sum' => 0.0,
          'rows_count' => 0,
        ],
        'warehouses' => [],
      ];
    }

    $rows = $this->database->query(
      'SELECT r.id, r.record_date, r.exp_date, r.warehouse_id, r.nom_id, r.quantity, r.price,
              w.name AS warehouse_name,
              n.name AS nom_name, n.artikul AS nom_artikul, n.unit AS nom_unit
       FROM {puls_remains} r
       LEFT JOIN {puls_warehouse} w ON w.id = r.warehouse_id
       LEFT JOIN {puls_nomenclature} n ON n.id = r.nom_id
       WHERE r.record_date = :d
       ORDER BY w.name ASC, n.name ASC, r.exp_date ASC',
      [':d' => $latestDate]
    )->fetchAll();

    $snapTs = strtotime($latestDate . ' 00:00:00 UTC') ?: time();
    $warehouses = [];
    $totals = [
      'total_qty' => 0.0,
      'expired_qty' => 0.0,
      'lt90_qty' => 0.0,
      'lt180_qty' => 0.0,
      'ok_qty' => 0.0,
      'expired_sum' => 0.0,
      'rows_count' => count($rows),
    ];

    foreach ($rows as $row) {
      $whId = (int) $row->warehouse_id;
      $whName = trim((string) ($row->warehouse_name ?? 'Склад #' . $whId));
      if (!isset($warehouses[$whId])) {
        $warehouses[$whId] = [
          'row_id' => 'wh-' . $whId,
          'name' => $whName,
          'total_qty' => 0.0,
          'expired_qty' => 0.0,
          'lt90_qty' => 0.0,
          'lt180_qty' => 0.0,
          'ok_qty' => 0.0,
          'expired_sum' => 0.0,
          'items' => [],
        ];
      }

      $qty = (float) $row->quantity;
      $price = (float) $row->price;
      $expRaw = (string) ($row->exp_date ?? '');
      $status = 'ok';
      $daysLeft = NULL;

      if ($expRaw !== '') {
        $expTs = strtotime($expRaw . ' 00:00:00 UTC');
        if ($expTs !== FALSE) {
          $daysLeft = (int) floor(($expTs - $snapTs) / 86400);
          if ($daysLeft <= 0) {
            $status = 'expired';
          }
          elseif ($daysLeft <= self::WARN_RED_DAYS) {
            $status = 'lt90';
          }
          elseif ($daysLeft <= self::WARN_ORANGE_DAYS) {
            $status = 'lt180';
          }
        }
      }

      $warehouses[$whId]['total_qty'] += $qty;
      $totals['total_qty'] += $qty;

      if ($status === 'expired') {
        $warehouses[$whId]['expired_qty'] += $qty;
        $warehouses[$whId]['expired_sum'] += $qty * $price;
        $totals['expired_qty'] += $qty;
        $totals['expired_sum'] += $qty * $price;
      }
      elseif ($status === 'lt90') {
        $warehouses[$whId]['lt90_qty'] += $qty;
        $totals['lt90_qty'] += $qty;
      }
      elseif ($status === 'lt180') {
        $warehouses[$whId]['lt180_qty'] += $qty;
        $totals['lt180_qty'] += $qty;
      }
      else {
        $warehouses[$whId]['ok_qty'] += $qty;
        $totals['ok_qty'] += $qty;
      }

      $warehouses[$whId]['items'][] = [
        'row_id' => 'rm-' . (int) $row->id,
        'parent_id' => $warehouses[$whId]['row_id'],
        'nom_name' => trim((string) ($row->nom_name ?? 'Номенклатура #' . (int) $row->nom_id)),
        'artikul' => trim((string) ($row->nom_artikul ?? '')),
        'unit' => trim((string) ($row->nom_unit ?? '')),
        'exp_date' => $expRaw !== '' ? date('d.m.Y', strtotime($expRaw)) : 'Без срока',
        'exp_date_raw' => $expRaw,
        'days_left' => $daysLeft,
        'status' => $status,
        'quantity' => $qty,
        'price' => $price,
        'sum' => $qty * $price,
      ];
    }

    // Сортируем склады по убыванию проблемных остатков.
    uasort($warehouses, static function (array $a, array $b): int {
      $sa = $a['expired_qty'] * 1000 + $a['lt90_qty'] * 10 + $a['lt180_qty'];
      $sb = $b['expired_qty'] * 1000 + $b['lt90_qty'] * 10 + $b['lt180_qty'];
      return $sb <=> $sa;
    });

    return [
      'has_data' => $rows !== [],
      'snapshot_date' => $latestDate,
      'snapshot_formatted' => date('d.m.Y', strtotime($latestDate)),
      'totals' => $totals,
      'warehouses' => array_values($warehouses),
    ];
  }

}
