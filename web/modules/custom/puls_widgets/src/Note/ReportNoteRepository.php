<?php

declare(strict_types=1);

namespace Drupal\puls_widgets\Note;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Database\Connection;

/**
 * Репозиторий текстовых выводов и примечаний аналитика (puls_report_note).
 */
final class ReportNoteRepository {

  private const ALLOWED_TAGS = ['p', 'br', 'strong', 'b', 'em', 'i', 'ul', 'ol', 'li', 'a', 'span'];

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * Загружает примечание для конкретного виджета, компании и отчётной даты.
   */
  public function getNote(string $widget_id, int $company_id, string $period_date): ?object {
    $query = $this->database->select('puls_report_note', 'n');
    $query->leftJoin('users_field_data', 'u', 'u.uid = n.author_uid');
    $query->fields('n', ['id', 'widget_id', 'company_id', 'period_date', 'summary_html', 'author_uid', 'updated_at']);
    $query->addField('u', 'name', 'author_name');
    $query->condition('n.widget_id', $widget_id);
    $query->condition('n.company_id', $company_id);
    $query->condition('n.period_date', $period_date);
    $row = $query->execute()->fetchObject();
    if (!$row) {
      return NULL;
    }

    $row->summary_html = Xss::filter((string) $row->summary_html, self::ALLOWED_TAGS);
    $row->summary_text = $this->htmlToPlainText($row->summary_html);
    return $row;
  }

  /**
   * Пакетная загрузка примечаний для списка виджетов раздела.
   *
   * @param string[] $widget_ids
   *
   * @return array<string, object>
   */
  public function getNotesForSection(array $widget_ids, int $company_id, string $period_date): array {
    if ($widget_ids === [] || $company_id <= 0) {
      return [];
    }

    $query = $this->database->select('puls_report_note', 'n');
    $query->leftJoin('users_field_data', 'u', 'u.uid = n.author_uid');
    $query->fields('n', ['id', 'widget_id', 'company_id', 'period_date', 'summary_html', 'author_uid', 'updated_at']);
    $query->addField('u', 'name', 'author_name');
    $query->condition('n.widget_id', array_values($widget_ids), 'IN');
    $query->condition('n.company_id', $company_id);
    $query->condition('n.period_date', $period_date);

    $notes = [];
    foreach ($query->execute() as $row) {
      $row->summary_html = Xss::filter((string) $row->summary_html, self::ALLOWED_TAGS);
      $row->summary_text = $this->htmlToPlainText($row->summary_html);
      $notes[(string) $row->widget_id] = $row;
    }
    return $notes;
  }

  /**
   * Сохраняет или удаляет примечание (если текст пустой).
   */
  public function saveNote(
    string $widget_id,
    int $company_id,
    string $period_date,
    string $raw_input,
    int $author_uid,
  ): ?object {
    $trimmed = trim($raw_input);
    if ($trimmed === '') {
      $this->deleteNote($widget_id, $company_id, $period_date);
      return NULL;
    }

    // Если текст без HTML-тегов, превращаем абзацы в чистый <p>/<br>.
    if ($trimmed === strip_tags($trimmed)) {
      $paragraphs = preg_split("/\r?\n\s*\r?\n/", $trimmed) ?: [$trimmed];
      $html_parts = [];
      foreach ($paragraphs as $paragraph) {
        $escaped = Html::escape(trim($paragraph));
        $html_parts[] = '<p>' . nl2br($escaped, FALSE) . '</p>';
      }
      $safe_html = implode('', $html_parts);
    }
    else {
      $safe_html = Xss::filter($trimmed, self::ALLOWED_TAGS);
    }

    $now = time();
    $this->database->merge('puls_report_note')
      ->keys([
        'widget_id' => $widget_id,
        'company_id' => $company_id,
        'period_date' => $period_date,
      ])
      ->fields([
        'summary_html' => $safe_html,
        'author_uid' => $author_uid,
        'updated_at' => $now,
      ])
      ->execute();

    return $this->getNote($widget_id, $company_id, $period_date);
  }

  /**
   * Удаляет примечание.
   */
  public function deleteNote(string $widget_id, int $company_id, string $period_date): void {
    $this->database->delete('puls_report_note')
      ->condition('widget_id', $widget_id)
      ->condition('company_id', $company_id)
      ->condition('period_date', $period_date)
      ->execute();
  }

  /**
   * Преобразует сохранённый HTML примечания в читаемый текст для textarea.
   */
  private function htmlToPlainText(string $html): string {
    $text = preg_replace('/<\s*br\s*\/?>/i', "\n", $html) ?? $html;
    $text = preg_replace('/<\/\s*(p|div|li)\s*>/i', "\n", $text) ?? $text;
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    return trim($text);
  }

}
