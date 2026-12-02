<?php

declare(strict_types=1);

namespace Drupal\puls_tracker\Service;

use Drupal\Core\Database\Connection;
use Drupal\puls_migrate_d7\Service\LegacyConnectionFactory;

//<editor-fold defaultstate="collapsed" desc="Описание: мигратор ссылок и статистики QR-трекера из Drupal 7">
// Назначение: переносит записи eck_tracker_link (и связанные поля outbound_link, source, note,
// stat/tls_*) со строгим сохранением первичных ключей id (1, 3..13), чтобы напечатанные на
// канистрах QR-коды вида /tracker/{id} продолжали работать без изменений.
//</editor-fold>

/**
 * Сервис миграции ссылок и кликов трекера из Drupal 7 (eck_tracker_link).
 */
final class TrackerMigrator {

  public function __construct(
    private readonly Connection $database,
    private readonly LegacyConnectionFactory $legacyFactory,
  ) {}

  /**
   * Выполняет перенос eck_tracker_link из БД Drupal 7 в puls_tracker_link/click.
   *
   * @return array<string, int>
   */
  public function migrate(?Connection $legacy = NULL): array {
    $legacy ??= $this->legacyFactory->getConnection('legacy');
    if (!$legacy->schema()->tableExists('eck_tracker_link')) {
      return ['links' => 0, 'clicks' => 0];
    }

    $hasOutbound = $legacy->schema()->tableExists('field_data_field_tl_outbound_link');
    $hasSource = $legacy->schema()->tableExists('field_data_field_tl_source');
    $hasNote = $legacy->schema()->tableExists('field_data_field_tl_note');

    $sql = 'SELECT l.id, l.title, l.uid, l.created, l.changed';
    $sql .= $hasOutbound ? ', o.field_tl_outbound_link_value AS outbound_url' : ', NULL AS outbound_url';
    $sql .= $hasSource ? ', t.name AS source_name' : ', NULL AS source_name';
    $sql .= $hasNote ? ', n.field_tl_note_value AS note' : ', NULL AS note';
    $sql .= ' FROM {eck_tracker_link} l';
    if ($hasOutbound) {
      $sql .= ' LEFT JOIN {field_data_field_tl_outbound_link} o ON o.entity_id = l.id AND o.entity_type = :et AND o.deleted = 0 AND o.delta = 0';
    }
    if ($hasSource) {
      $sql .= ' LEFT JOIN {field_data_field_tl_source} s ON s.entity_id = l.id AND s.entity_type = :et AND s.deleted = 0 AND s.delta = 0'
        . ' LEFT JOIN {taxonomy_term_data} t ON t.tid = s.field_tl_source_tid';
    }
    if ($hasNote) {
      $sql .= ' LEFT JOIN {field_data_field_tl_note} n ON n.entity_id = l.id AND n.entity_type = :et AND n.deleted = 0 AND n.delta = 0';
    }
    $sql .= ' ORDER BY l.id ASC';

    $params = ($hasOutbound || $hasSource || $hasNote) ? [':et' => 'tracker_link'] : [];
    $rows = $legacy->query($sql, $params)->fetchAll();

    // Находим статистику переходов из ECK field collection (если таблица заполнена).
    $clicksByLink = [];
    if ($legacy->schema()->tableExists('field_data_field_tl_stat') && $legacy->schema()->tableExists('field_data_field_tls_date')) {
      $hasRef = $legacy->schema()->tableExists('field_data_field_tls_referer');
      $hasUa = $legacy->schema()->tableExists('field_data_field_tls_user_agent');
      $cSql = 'SELECT st.entity_id AS link_id, dt.field_tls_date_value AS clicked_at';
      $cSql .= $hasRef ? ', ref.field_tls_referer_value AS referer' : ', NULL AS referer';
      $cSql .= $hasUa ? ', ua.field_tls_user_agent_value AS user_agent' : ', NULL AS user_agent';
      $cSql .= ' FROM {field_data_field_tl_stat} st'
        . ' INNER JOIN {field_data_field_tls_date} dt ON dt.entity_id = st.field_tl_stat_value AND dt.deleted = 0';
      if ($hasRef) {
        $cSql .= ' LEFT JOIN {field_data_field_tls_referer} ref ON ref.entity_id = st.field_tl_stat_value AND ref.deleted = 0';
      }
      if ($hasUa) {
        $cSql .= ' LEFT JOIN {field_data_field_tls_user_agent} ua ON ua.entity_id = st.field_tl_stat_value AND ua.deleted = 0';
      }
      $cSql .= ' WHERE st.deleted = 0 ORDER BY st.entity_id ASC, dt.field_tls_date_value ASC';

      foreach ($legacy->query($cSql)->fetchAll() as $cr) {
        $lid = (int) $cr->link_id;
        $clicksByLink[$lid][] = [
          'link_id' => $lid,
          'clicked_at' => (int) ($cr->clicked_at ?? 0),
          'referer' => mb_substr(trim((string) ($cr->referer ?? '')), 0, 512),
          'user_agent' => mb_substr(trim((string) ($cr->user_agent ?? '')), 0, 512),
        ];
      }
    }

    $migratedLinks = 0;
    $migratedClicks = 0;
    $maxId = 0;

    foreach ($rows as $row) {
      $id = (int) $row->id;
      $maxId = max($maxId, $id);
      $linkClicks = $clicksByLink[$id] ?? [];
      $lastClick = 0;
      foreach ($linkClicks as $cl) {
        $lastClick = max($lastClick, $cl['clicked_at']);
      }

      // Сохраняем оригинальный ID (критично для напечатанных QR-кодов на канистрах).
      $this->database->merge('puls_tracker_link')
        ->keys(['id' => $id])
        ->fields([
          'title' => mb_substr(trim((string) $row->title), 0, 255),
          'outbound_url' => mb_substr(trim((string) ($row->outbound_url ?? '')), 0, 1024),
          'source_name' => mb_substr(trim((string) ($row->source_name ?? '')), 0, 128),
          'note' => trim((string) ($row->note ?? '')),
          'is_active' => 1,
          'clicks_count' => count($linkClicks),
          'last_click_at' => $lastClick,
          'uid' => (int) ($row->uid ?? 0),
          'created_at' => (int) ($row->created ?? time()),
          'updated_at' => (int) ($row->changed ?? time()),
        ])
        ->execute();
      $migratedLinks++;

      if ($linkClicks !== []) {
        $this->database->delete('puls_tracker_click')->condition('link_id', $id)->execute();
        foreach (array_chunk($linkClicks, 500) as $chunk) {
          $ins = $this->database->insert('puls_tracker_click')->fields(['link_id', 'clicked_at', 'referer', 'user_agent']);
          foreach ($chunk as $cl) {
            $ins->values($cl);
          }
          $ins->execute();
          $migratedClicks += count($chunk);
        }
      }
    }

    if ($maxId > 0) {
      $this->database->query('ALTER TABLE {puls_tracker_link} AUTO_INCREMENT = ' . ($maxId + 1));
    }

    return ['links' => $migratedLinks, 'clicks' => $migratedClicks];
  }

}
