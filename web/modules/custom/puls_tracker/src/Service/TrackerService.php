<?php

declare(strict_types=1);

namespace Drupal\puls_tracker\Service;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис CRUD и статистики переходов QR/URL-трекера">
// Назначение: управляет ссылками (/tracker/{id}) в таблице puls_tracker_link,
// атомарно фиксирует переходы в puls_tracker_click и формирует дневную статистику.
//</editor-fold>

/**
 * Сервис управления ссылками и статистикой переходов QR/URL-трекера.
 */
final class TrackerService {

  public const FALLBACK_URL = 'https://kccc.group';

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * Возвращает список всех ссылок трекера с опциональным текстовым фильтром.
   *
   * @return array<int, object>
   */
  public function listLinks(string $search = ''): array {
    $query = $this->database->select('puls_tracker_link', 'l')
      ->fields('l')
      ->orderBy('id', 'DESC');

    $q = trim($search);
    if ($q !== '') {
      $or = $query->orConditionGroup()
        ->condition('title', '%' . $this->database->escapeLike($q) . '%', 'LIKE')
        ->condition('outbound_url', '%' . $this->database->escapeLike($q) . '%', 'LIKE')
        ->condition('source_name', '%' . $this->database->escapeLike($q) . '%', 'LIKE');
      $query->condition($or);
    }

    return $query->execute()->fetchAll();
  }

  /**
   * Возвращает ссылку по ID или NULL.
   */
  public function getLink(int $id): ?object {
    $row = $this->database->select('puls_tracker_link', 'l')
      ->fields('l')
      ->condition('id', $id)
      ->range(0, 1)
      ->execute()
      ->fetchObject();

    return $row ?: NULL;
  }

  /**
   * Создаёт новую ссылку и возвращает её ID.
   *
   * @param array<string, mixed> $values
   */
  public function createLink(array $values): int {
    $now = time();
    return (int) $this->database->insert('puls_tracker_link')
      ->fields([
        'title' => mb_substr(trim((string) ($values['title'] ?? '')), 0, 255),
        'outbound_url' => mb_substr(trim((string) ($values['outbound_url'] ?? '')), 0, 1024),
        'source_name' => mb_substr(trim((string) ($values['source_name'] ?? '')), 0, 128),
        'note' => trim((string) ($values['note'] ?? '')),
        'is_active' => !empty($values['is_active']) ? 1 : 0,
        'clicks_count' => 0,
        'last_click_at' => 0,
        'uid' => (int) ($values['uid'] ?? 0),
        'created_at' => $now,
        'updated_at' => $now,
      ])
      ->execute();
  }

  /**
   * Обновляет существующую ссылку.
   *
   * @param array<string, mixed> $values
   */
  public function updateLink(int $id, array $values): void {
    $this->database->update('puls_tracker_link')
      ->fields([
        'title' => mb_substr(trim((string) ($values['title'] ?? '')), 0, 255),
        'outbound_url' => mb_substr(trim((string) ($values['outbound_url'] ?? '')), 0, 1024),
        'source_name' => mb_substr(trim((string) ($values['source_name'] ?? '')), 0, 128),
        'note' => trim((string) ($values['note'] ?? '')),
        'is_active' => !empty($values['is_active']) ? 1 : 0,
        'updated_at' => time(),
      ])
      ->condition('id', $id)
      ->execute();
  }

  /**
   * Удаляет ссылку и её историю переходов.
   */
  public function deleteLink(int $id): void {
    $this->database->delete('puls_tracker_click')->condition('link_id', $id)->execute();
    $this->database->delete('puls_tracker_link')->condition('id', $id)->execute();
  }

  /**
   * Регистрирует анонимный переход по ссылке и возвращает целевой URL для 302-редиректа.
   */
  public function trackAndResolveTarget(int $id, string $referer = '', string $userAgent = ''): string {
    $link = $this->getLink($id);
    if (!$link || (int) $link->is_active !== 1) {
      return self::FALLBACK_URL;
    }

    $now = time();
    $this->database->insert('puls_tracker_click')
      ->fields([
        'link_id' => $id,
        'clicked_at' => $now,
        'referer' => mb_substr(trim($referer), 0, 512),
        'user_agent' => mb_substr(trim($userAgent), 0, 512),
      ])
      ->execute();

    $this->database->query(
      'UPDATE {puls_tracker_link} SET clicks_count = clicks_count + 1, last_click_at = :ts WHERE id = :id',
      [':ts' => $now, ':id' => $id]
    );

    return $this->sanitizeOutboundUrl((string) $link->outbound_url);
  }

  /**
   * Возвращает детальную статистику переходов по ссылке.
   *
   * @return array<string, mixed>
   */
  public function getLinkStats(int $id): array {
    $clicks = $this->database->select('puls_tracker_click', 'c')
      ->fields('c')
      ->condition('link_id', $id)
      ->orderBy('clicked_at', 'DESC')
      ->range(0, 500)
      ->execute()
      ->fetchAll();

    $daily = [];
    $topReferers = [];
    foreach ($clicks as $c) {
      $day = date('d.m.Y', (int) $c->clicked_at);
      $dayKey = date('Y-m-d', (int) $c->clicked_at);
      $daily[$dayKey]['label'] = $day;
      $daily[$dayKey]['count'] = ($daily[$dayKey]['count'] ?? 0) + 1;

      $ref = trim((string) $c->referer);
      $refHost = $ref !== '' ? (parse_url($ref, PHP_URL_HOST) ?: $ref) : 'Прямой переход / QR-скан';
      $topReferers[$refHost] = ($topReferers[$refHost] ?? 0) + 1;
    }

    ksort($daily);
    arsort($topReferers);

    return [
      'clicks' => $clicks,
      'daily_labels' => array_column($daily, 'label'),
      'daily_counts' => array_column($daily, 'count'),
      'top_referers' => array_slice($topReferers, 0, 8, TRUE),
      'last_30d' => count(array_filter($clicks, static fn(object $c): bool => (int) $c->clicked_at >= time() - 30 * 86400)),
    ];
  }

  /**
   * Проверяет схему целевого URL (http/https), при пустом/небезопасном возвращает fallback.
   */
  public function sanitizeOutboundUrl(string $rawUrl): string {
    $url = trim($rawUrl);
    if ($url === '') {
      return self::FALLBACK_URL;
    }
    if (!preg_match('#^https?://#i', $url)) {
      return self::FALLBACK_URL;
    }
    return $url;
  }

}
