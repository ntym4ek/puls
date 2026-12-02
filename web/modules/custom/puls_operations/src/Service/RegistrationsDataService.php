<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Service;

use Drupal\Core\Database\Connection;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис реестра государственных регистраций СЗР">
// Назначение: формирует данные для 3 вкладок (/d/registrations) по правилам legacy dep_7:
// - Действующие (reg_type='base', status=1);
// - Продления и новые (reg_type='ext' или будущие base);
// - Расширения (reg_type='add');
// а также рассчитывает предупреждения о сроках действия (4 года, 5 лет, 180 дней перекрытия, разрыв).
//</editor-fold>

/**
 * Сервис данных раздела «Регистрации СЗР» (/d/registrations).
 */
final class RegistrationsDataService {

  public const DAYS_RED = 365 * 4;
  public const DAYS_ORANGE = 365 * 5;
  public const DAYS_OVERLAP_ORANGE = 180;

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * Загружает и классифицирует все регистрации СЗР из puls_registration*.
   *
   * @return array<string, mixed>
   */
  public function getRegistryData(?int $filterNomId = NULL): array {
    $rows = $this->database->query(
      'SELECT id, external_id, base_reg_id, reg_type, cert_number, reg_number, date_from, date_to, status
       FROM {puls_registration}
       ORDER BY date_to ASC, id ASC'
    )->fetchAll();

    // Связанные номенклатуры.
    $nomsByReg = [];
    $allNoms = [];
    $nomLinks = $this->database->query(
      'SELECT rn.reg_id, n.id AS nom_id, n.name AS nom_name
       FROM {puls_registration_nom} rn
       INNER JOIN {puls_nomenclature} n ON n.id = rn.nom_id
       ORDER BY n.name ASC'
    )->fetchAll();
    foreach ($nomLinks as $link) {
      $rid = (int) $link->reg_id;
      $nid = (int) $link->nom_id;
      $name = $this->cleanNomName((string) $link->nom_name);
      $nomsByReg[$rid][$nid] = $name;
      $allNoms[$nid] = $name;
    }
    asort($allNoms);

    // Связанные культуры.
    $culturesByReg = [];
    $cultLinks = $this->database->query(
      'SELECT rc.reg_id, c.id AS culture_id, c.name AS culture_name
       FROM {puls_registration_culture} rc
       INNER JOIN {puls_culture} c ON c.id = rc.culture_id
       ORDER BY c.name ASC'
    )->fetchAll();
    foreach ($cultLinks as $link) {
      $culturesByReg[(int) $link->reg_id][] = trim((string) $link->culture_name);
    }

    // Группируем потомков (продления/расширения) по base_reg_id.
    $childrenByBase = [];
    foreach ($rows as $row) {
      $baseId = (int) $row->base_reg_id;
      if ($baseId > 0) {
        $childrenByBase[$baseId][] = $row;
      }
    }

    $todayTs = strtotime(date('Y-m-d') . ' 00:00:00 UTC') ?: time();
    $active = [];
    $extensions = [];
    $additions = [];
    $matchedBaseIds = [];

    $stats = [
      'active_count' => 0,
      'red_count' => 0,
      'orange_count' => 0,
      'green_count' => 0,
      'ext_count' => 0,
      'add_count' => 0,
    ];

    foreach ($rows as $row) {
      $regId = (int) $row->id;
      $nomMap = $nomsByReg[$regId] ?? [];
      $cultures = $culturesByReg[$regId] ?? [];
      $fromRaw = (string) ($row->date_from ?? '');
      $toRaw = (string) ($row->date_to ?? '');
      $fromTs = $fromRaw !== '' ? (strtotime($fromRaw . ' 00:00:00 UTC') ?: 0) : 0;
      $toTs = $toRaw !== '' ? (strtotime($toRaw . ' 00:00:00 UTC') ?: 0) : 0;

      if ((string) $row->reg_type === 'base' && (int) $row->status === 1) {
        if ($filterNomId !== NULL && !isset($nomMap[$filterNomId])) {
          continue;
        }
        $matchedBaseIds[$regId] = TRUE;

        $hasExt = FALSE;
        $hasAdd = FALSE;
        $extRow = NULL;
        foreach ($childrenByBase[$regId] ?? [] as $child) {
          if ((string) $child->reg_type === 'add' || (string) $child->date_to === $toRaw) {
            $hasAdd = TRUE;
          }
          else {
            $hasExt = TRUE;
            $extRow = $child;
          }
        }

        // Расчёт предупреждений строго по правилам dep_7.
        $alertLevel = 'neutral';
        $alertText = 'Действует';
        $tags = [];

        if ($hasExt) {
          $tags[] = 'Есть продление';
          $alertLevel = 'green';
        }
        if ($hasAdd) {
          $tags[] = 'Есть расширение';
        }

        if ($extRow && !empty($extRow->date_from) && $toTs > 0) {
          $extFromTs = strtotime((string) $extRow->date_from . ' 00:00:00 UTC') ?: 0;
          if ($extFromTs > $toTs) {
            $gapDays = (int) ceil(($extFromTs - $toTs) / 86400);
            $alertLevel = 'red';
            $tags[] = 'Разрыв ' . $gapDays . ' дн.';
          }
          else {
            $overlapDays = (int) ceil(($toTs - $extFromTs) / 86400);
            if ($overlapDays < self::DAYS_OVERLAP_ORANGE) {
              $alertLevel = 'orange';
              $tags[] = 'Запас ' . $overlapDays . ' дн.';
            }
          }
        }
        elseif (!$hasExt && $toTs > 0) {
          $daysRemaining = ($toTs - $todayTs) / 86400;
          if ($daysRemaining < self::DAYS_RED) {
            $alertLevel = 'red';
            $tags[] = $daysRemaining < 0 ? 'Истекла' : 'Менее 4 лет (нет продления)';
          }
          elseif ($daysRemaining < self::DAYS_ORANGE) {
            $alertLevel = 'orange';
            $tags[] = 'Менее 5 лет (нет продления)';
          }
        }

        if ($tags !== []) {
          $alertText = implode(', ', $tags);
        }

        $stats['active_count']++;
        if ($alertLevel === 'red') {
          $stats['red_count']++;
        }
        elseif ($alertLevel === 'orange') {
          $stats['orange_count']++;
        }
        elseif ($alertLevel === 'green') {
          $stats['green_count']++;
        }

        $active[] = [
          'id' => $regId,
          'base_reg_id' => (int) $row->base_reg_id,
          'noms_text' => implode(', ', $nomMap) ?: '—',
          'cert_number' => trim((string) $row->cert_number),
          'reg_number' => trim((string) $row->reg_number),
          'date_from' => $fromRaw !== '' ? date('d.m.Y', $fromTs) : '—',
          'date_to' => $toRaw !== '' ? date('d.m.Y', $toTs) : '—',
          'date_to_raw' => $toRaw,
          'cultures' => $cultures,
          'cultures_text' => implode(', ', $cultures),
          'alert_level' => $alertLevel,
          'alert_text' => $alertText,
          'has_ext' => $hasExt,
        ];
      }
    }

    // Вкладки «Продления и новые» и «Расширения».
    foreach ($rows as $row) {
      $regId = (int) $row->id;
      $baseId = (int) $row->base_reg_id;
      $nomMap = $nomsByReg[$regId] ?? [];
      $cultures = $culturesByReg[$regId] ?? [];
      $fromRaw = (string) ($row->date_from ?? '');
      $toRaw = (string) ($row->date_to ?? '');
      $fromTs = $fromRaw !== '' ? (strtotime($fromRaw . ' 00:00:00 UTC') ?: 0) : 0;
      $toTs = $toRaw !== '' ? (strtotime($toRaw . ' 00:00:00 UTC') ?: 0) : 0;

      $matchesFilter = ($filterNomId === NULL)
        || isset($nomMap[$filterNomId])
        || ($baseId > 0 && isset($matchedBaseIds[$baseId]));
      if (!$matchesFilter) {
        continue;
      }

      $item = [
        'id' => $regId,
        'base_reg_id' => $baseId,
        'noms_text' => implode(', ', $nomMap) ?: '—',
        'cert_number' => trim((string) $row->cert_number),
        'reg_number' => trim((string) $row->reg_number),
        'date_from' => $fromRaw !== '' ? date('d.m.Y', $fromTs) : '—',
        'date_to' => $toRaw !== '' ? date('d.m.Y', $toTs) : '—',
        'date_from_raw' => $fromRaw,
        'date_to_raw' => $toRaw,
        'cultures' => $cultures,
        'cultures_text' => implode(', ', $cultures),
      ];

      if ((string) $row->reg_type === 'ext' || ((string) $row->reg_type === 'base' && (int) $row->status === 0 && $fromTs > $todayTs)) {
        $extensions[] = $item;
        $stats['ext_count']++;
      }
      elseif ((string) $row->reg_type === 'add') {
        $additions[] = $item;
        $stats['add_count']++;
      }
    }

    usort($extensions, static fn(array $a, array $b): int => strcmp($a['date_from_raw'], $b['date_from_raw']));

    return [
      'nomenclatures' => $allNoms,
      'filter_nom_id' => $filterNomId,
      'stats' => $stats,
      'active' => $active,
      'extensions' => $extensions,
      'additions' => $additions,
    ];
  }

  /**
   * Очищает технический суффикс «(ТД КЧХК)» из названий препаратов как в legacy.
   */
  private function cleanNomName(string $raw): string {
    $clean = preg_replace('/\s*\(ТД\s*КЧХК\)/iu', '', $raw) ?? $raw;
    return trim($clean);
  }

}
