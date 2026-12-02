<?php

declare(strict_types=1);

namespace Drupal\puls_import\Service;

use Drupal\Core\Database\Connection;
use Drupal\puls_import\Service\V2\CanonicalStreamRegistry;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис SLA-мониторинга свежести потоков 1С">
// Назначение: оценивает актуальность данных по всем 16 каноническим потокам v2 (с учётом связанных
// старых масок v1 из puls_import_log) и по всем 26 legacy-потокам v1.
// Рассчитывает возраст последнего успешного импорта, открытые записи карантина и статус (ok/warning/overdue/never).
//</editor-fold>

/**
 * Мониторинг SLA свежести потоков импорта 1С.
 */
final class ImportSlaService {

  public function __construct(
    private readonly Connection $database,
    private readonly CanonicalStreamRegistry $v2Registry,
  ) {}

  /**
   * Возвращает SLA-отчёт по 16 каноническим потокам v2 (учитывая и legacy-загрузки v1).
   *
   * @return array<int, array<string, mixed>>
   */
  public function getSlaReport(): array {
    $now = time();
    $statsByStream = $this->loadLastSuccessByStream();
    $openQuarantine = $this->loadOpenQuarantineCounts();
    $report = [];

    foreach ($this->v2Registry->getStreams() as $stream) {
      $sid = (string) $stream['id'];
      $slaHours = max(1, (int) ($stream['sla_hours'] ?? 48));

      // Ищем самую свежую успешную загрузку либо по самому v2-потоку, либо по его v1-предшественникам.
      $candidates = [$sid, ...($stream['legacy_streams'] ?? [])];
      $best = NULL;
      $usedProtocol = '—';
      foreach ($candidates as $candId) {
        if (!isset($statsByStream[$candId])) {
          continue;
        }
        $row = $statsByStream[$candId];
        if ($best === NULL || $row['created_at'] > $best['created_at']) {
          $best = $row;
          $usedProtocol = $row['protocol_version'];
        }
      }

      $lastTs = $best ? (int) $best['created_at'] : 0;
      $ageHours = $lastTs > 0 ? round(($now - $lastTs) / 3600, 1) : NULL;

      if ($lastTs === 0) {
        $status = 'never';
      }
      elseif ($ageHours > $slaHours) {
        $status = 'overdue';
      }
      elseif ($ageHours >= $slaHours * 0.8) {
        $status = 'warning';
      }
      else {
        $status = 'ok';
      }

      $report[] = [
        'id' => $sid,
        'title' => (string) $stream['title'],
        'category' => (string) $stream['category'],
        'protocol' => $usedProtocol,
        'sla_hours' => $slaHours,
        'last_success_at' => $lastTs,
        'last_success_formatted' => $lastTs > 0 ? date('d.m.Y H:i', $lastTs) : 'Нет данных',
        'age_hours' => $ageHours,
        'status' => $status,
        'last_records' => $best ? (int) $best['records_processed'] : 0,
        'open_quarantine' => (int) ($openQuarantine[$sid] ?? 0),
        'legacy_streams' => $stream['legacy_streams'] ?? [],
      ];
    }

    return $report;
  }

  /**
   * Возвращает сводные счётчики по статусам SLA и открытому карантину.
   *
   * @return array{ok: int, warning: int, overdue: int, never: int, open_quarantine_total: int}
   */
  public function getSummaryCounts(): array {
    $counts = [
      'ok' => 0,
      'warning' => 0,
      'overdue' => 0,
      'never' => 0,
      'open_quarantine_total' => 0,
    ];

    foreach ($this->getSlaReport() as $item) {
      $st = (string) $item['status'];
      if (isset($counts[$st])) {
        $counts[$st]++;
      }
    }

    if ($this->database->schema()->tableExists('puls_import_quarantine')) {
      $counts['open_quarantine_total'] = (int) $this->database->select('puls_import_quarantine', 'q')
        ->condition('status', 'open')
        ->countQuery()
        ->execute()
        ->fetchField();
    }

    return $counts;
  }

  /**
   * Загружает время и объём последнего успешного импорта для каждого stream_id.
   *
   * @return array<string, array{created_at: int, records_processed: int, protocol_version: string}>
   */
  private function loadLastSuccessByStream(): array {
    if (!$this->database->schema()->tableExists('puls_import_log')) {
      return [];
    }

    $hasProtocol = $this->database->schema()->fieldExists('puls_import_log', 'protocol_version');
    $sql = $hasProtocol
      ? 'SELECT l.stream_id, l.created_at, l.records_processed, l.protocol_version
         FROM {puls_import_log} l
         INNER JOIN (
           SELECT stream_id, MAX(id) AS max_id
           FROM {puls_import_log}
           WHERE status IN (:st[])
           GROUP BY stream_id
         ) m ON m.max_id = l.id'
      : 'SELECT l.stream_id, l.created_at, l.records_processed, \'v1\' AS protocol_version
         FROM {puls_import_log} l
         INNER JOIN (
           SELECT stream_id, MAX(id) AS max_id
           FROM {puls_import_log}
           WHERE status IN (:st[])
           GROUP BY stream_id
         ) m ON m.max_id = l.id';

    $rows = $this->database->query($sql, [':st[]' => ['success', 'unchanged']])->fetchAll();
    $out = [];
    foreach ($rows as $row) {
      $out[(string) $row->stream_id] = [
        'created_at' => (int) $row->created_at,
        'records_processed' => (int) $row->records_processed,
        'protocol_version' => (string) ($row->protocol_version ?? 'v1'),
      ];
    }

    return $out;
  }

  /**
   * Подсчитывает количество открытых строк карантина по stream_id.
   *
   * @return array<string, int>
   */
  private function loadOpenQuarantineCounts(): array {
    if (!$this->database->schema()->tableExists('puls_import_quarantine')) {
      return [];
    }

    $rows = $this->database->query(
      "SELECT stream_id, COUNT(*) AS cnt FROM {puls_import_quarantine} WHERE status = 'open' GROUP BY stream_id"
    )->fetchAll();

    $out = [];
    foreach ($rows as $row) {
      $out[(string) $row->stream_id] = (int) $row->cnt;
    }
    return $out;
  }

}
