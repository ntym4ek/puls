<?php

declare(strict_types=1);

namespace Drupal\puls_widgets\Widget;

//<editor-fold defaultstate="collapsed" desc="Описание: форматтер метаданных источников данных для карточек виджетов">
// Назначение: формирует стандартизированный массив #data_source для шаблона puls_widget_card:
// - короткий бейдж (label) в шапке виджета: «1С:ERP», «1С:Бух», «Вручную», «ЦБ РФ» или их комбинация;
// - детальная расшифровка (details) для всплывающей подсказки по наведению (например, «План: Ручной ввод · Факт: 1С:ERP»);
// - семантический тип (kind) для цветового индикатора и флаг гибридного режима (is_hybrid).
//</editor-fold>

/**
 * Форматирует метаданные источника данных для карточки BI-виджета.
 */
final class DataSourceFormatter {

  /**
   * Справочник отображаемых подписей источников и порядок их сортировки.
   *
   * @var array<string, array{short: string, full: string}>
   */
  private const SOURCES = [
    'erp' => ['short' => '1С:ERP', 'full' => '1С:ERP'],
    'buh' => ['short' => '1С:Бух', 'full' => '1С:Бухгалтерия'],
    '1c' => ['short' => '1С', 'full' => '1С'],
    'cbr' => ['short' => 'ЦБ РФ', 'full' => 'ЦБ РФ'],
    'manual' => ['short' => 'Вручную', 'full' => 'Ручной ввод'],
  ];

  /**
   * Приоритет сортировки кодов источников.
   *
   * @var array<int, string>
   */
  private const PRIORITY = ['erp', 'buh', '1c', 'cbr', 'manual'];

  /**
   * Формирует метаданные для единственного источника.
   *
   * @return array{label: string, details: array<int, string>, tooltip_text: string, kind: string, is_hybrid: bool}
   */
  public static function single(string $code, ?string $detail = NULL): array {
    $norm = self::normalizeCode($code) ?? '1c';
    $details = [$detail !== NULL && trim($detail) !== '' ? trim($detail) : ('Источник данных: ' . self::fullLabel($norm))];

    return [
      'label' => self::shortLabel($norm),
      'details' => $details,
      'tooltip_text' => implode(' · ', $details),
      'kind' => $norm,
      'is_hybrid' => FALSE,
    ];
  }

  /**
   * Формирует метаданные из произвольного набора кодов источников.
   *
   * @param array<int, string> $codes
   *
   * @return array{label: string, details: array<int, string>, tooltip_text: string, kind: string, is_hybrid: bool}|null
   */
  public static function fromCodes(array $codes, string $prefix = 'Источник данных'): ?array {
    $unique = self::normalizeList($codes);
    if ($unique === []) {
      return NULL;
    }

    if (count($unique) === 1) {
      $code = $unique[0];
      $detail = $prefix !== 'Источник данных'
        ? ($prefix . ': ' . self::fullLabel($code))
        : NULL;
      return self::single($code, $detail);
    }

    $full_labels = array_map(static fn(string $c): string => self::fullLabel($c), $unique);
    $details = [$prefix . ': ' . implode(', ', $full_labels)];

    return [
      'label' => self::buildCompactLabel($unique),
      'details' => $details,
      'tooltip_text' => implode(' · ', $details),
      'kind' => 'hybrid',
      'is_hybrid' => TRUE,
    ];
  }

  /**
   * Формирует метаданные для графиков/таблиц с отдельными источниками плана и факта.
   *
   * @param array<int, string> $plan_codes
   * @param array<int, string> $fact_codes
   *
   * @return array{label: string, details: array<int, string>, tooltip_text: string, kind: string, is_hybrid: bool}|null
   */
  public static function planFact(array $plan_codes, array $fact_codes): ?array {
    $plan = self::normalizeList($plan_codes);
    $fact = self::normalizeList($fact_codes);
    $all = self::normalizeList(array_merge($plan, $fact));

    if ($all === []) {
      return NULL;
    }

    if (count($all) === 1) {
      $code = $all[0];
      $full = self::fullLabel($code);
      if ($plan !== [] && $fact !== []) {
        $detail = 'План и факт: ' . $full;
      }
      elseif ($plan !== []) {
        $detail = 'План: ' . $full;
      }
      else {
        $detail = 'Факт: ' . $full;
      }

      return [
        'label' => self::shortLabel($code),
        'details' => [$detail],
        'tooltip_text' => $detail,
        'kind' => $code,
        'is_hybrid' => FALSE,
      ];
    }

    $details = [];
    if ($plan !== []) {
      $details[] = 'План: ' . implode(', ', array_map(static fn(string $c): string => self::fullLabel($c), $plan));
    }
    if ($fact !== []) {
      $details[] = 'Факт: ' . implode(', ', array_map(static fn(string $c): string => self::fullLabel($c), $fact));
    }

    return [
      'label' => self::buildCompactLabel($all),
      'details' => $details,
      'tooltip_text' => implode(' · ', $details),
      'kind' => 'hybrid',
      'is_hybrid' => TRUE,
    ];
  }

  /**
   * Формирует метаданные из нескольких именованных ролей (например, основная ДЗ и юр. работа).
   *
   * @param array<int, array{role: string, codes: array<int, string>}> $parts
   *
   * @return array{label: string, details: array<int, string>, tooltip_text: string, kind: string, is_hybrid: bool}|null
   */
  public static function combined(array $parts): ?array {
    $all_codes = [];
    $details = [];

    foreach ($parts as $part) {
      $role = trim((string) ($part['role'] ?? ''));
      $codes = self::normalizeList((array) ($part['codes'] ?? []));
      if ($codes === []) {
        continue;
      }
      $all_codes = array_merge($all_codes, $codes);
      $full_list = implode(', ', array_map(static fn(string $c): string => self::fullLabel($c), $codes));
      $details[] = $role !== '' ? ($role . ': ' . $full_list) : $full_list;
    }

    $unique = self::normalizeList($all_codes);
    if ($unique === []) {
      return NULL;
    }

    if (count($unique) === 1) {
      $code = $unique[0];
      return [
        'label' => self::shortLabel($code),
        'details' => $details,
        'tooltip_text' => implode(' · ', $details),
        'kind' => $code,
        'is_hybrid' => FALSE,
      ];
    }

    return [
      'label' => self::buildCompactLabel($unique),
      'details' => $details,
      'tooltip_text' => implode(' · ', $details),
      'kind' => 'hybrid',
      'is_hybrid' => TRUE,
    ];
  }

  /**
   * Возвращает короткую подпись источника.
   */
  public static function shortLabel(string $code): string {
    return self::SOURCES[$code]['short'] ?? $code;
  }

  /**
   * Возвращает полную подпись источника для тултипа.
   */
  public static function fullLabel(string $code): string {
    return self::SOURCES[$code]['full'] ?? $code;
  }

  /**
   * Собирает компактный текст бейджа для нескольких источников.
   *
   * @param array<int, string> $unique
   */
  private static function buildCompactLabel(array $unique): string {
    $has_erp = in_array('erp', $unique, TRUE);
    $has_buh = in_array('buh', $unique, TRUE);
    $has_manual = in_array('manual', $unique, TRUE);

    if ($has_erp && $has_buh && $has_manual && count($unique) === 3) {
      return '1С + Вручную';
    }

    $short_labels = array_map(static fn(string $c): string => self::shortLabel($c), $unique);
    return implode(' + ', $short_labels);
  }

  /**
   * Нормализует, дедуплицирует и сортирует список кодов по приоритету.
   *
   * @param array<int, string> $codes
   *
   * @return array<int, string>
   */
  private static function normalizeList(array $codes): array {
    $set = [];
    foreach ($codes as $code) {
      $norm = self::normalizeCode((string) $code);
      if ($norm !== NULL) {
        $set[$norm] = TRUE;
      }
    }

    $sorted = [];
    foreach (self::PRIORITY as $p) {
      if (isset($set[$p])) {
        $sorted[] = $p;
      }
    }
    return $sorted;
  }

  /**
   * Приводит сырой код source_system к каноническому виду.
   */
  private static function normalizeCode(string $code): ?string {
    $clean = strtolower(trim($code));
    if ($clean === '') {
      return NULL;
    }

    return match ($clean) {
      'erp', '1c:erp', '1c_erp' => 'erp',
      'buh', '1c:buh', '1c_buh' => 'buh',
      '1c', '1с' => '1c',
      'cbr', 'цб', 'цб рф' => 'cbr',
      'manual', 'hand', 'вручную' => 'manual',
      default => isset(self::SOURCES[$clean]) ? $clean : NULL,
    };
  }

}
