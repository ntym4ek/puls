<?php

declare(strict_types=1);

namespace Drupal\puls_reports\Service;

use Drupal\Core\Database\Connection;
use Drupal\puls_core\Service\PulsContextService;
use Drupal\puls_storage\Repository\CompanyRepository;

//<editor-fold defaultstate="collapsed" desc="Описание: общий построитель SQL-запросов и таблиц для отчётов puls_reports">
// Назначение: централизует резолвинг источников (erp/buh/manual), делегирование Joy Premium (jp -> st),
// агрегацию помесячных серий из puls_trade_production, puls_cash_flow и puls_kpi_metric,
// а также форматирование таблиц план-факта и сезонов для графиков и выгрузки XLSX.
//</editor-fold>

/**
 * Общий помощник запросов и табличных представлений для модулей отчётности.
 */
final class ReportQueryHelper {

  private ?int $jpDirectionId = NULL;

  public function __construct(
    private readonly Connection $database,
    private readonly CompanyRepository $companyRepository,
    private readonly PulsContextService $contextService,
  ) {}

  /**
   * Возвращает объект компании по коду или NULL.
   */
  public function getCompanyByCode(string $code): ?object {
    return $this->companyRepository->getByCode($code);
  }

  /**
   * Возвращает список дочерних операционных компаний Холдинга (без gk и jp).
   *
   * @return array<int, object>
   */
  public function getHoldingEnterprises(): array {
    return $this->companyRepository->getHoldingLegalEntities();
  }

  /**
   * Находит ID ручного направления Joy Premium в справочнике puls_direction.
   */
  public function getJpDirectionId(): ?int {
    if ($this->jpDirectionId !== NULL) {
      return $this->jpDirectionId > 0 ? $this->jpDirectionId : NULL;
    }

    $id = $this->database->select('puls_direction', 'd')
      ->fields('d', ['id'])
      ->condition('d.source_system', 'manual')
      ->condition('d.name', '%JOY PREMIUM%', 'LIKE')
      ->orderBy('d.is_active', 'DESC')
      ->orderBy('d.id', 'ASC')
      ->range(0, 1)
      ->execute()
      ->fetchField();

    $this->jpDirectionId = $id ? (int) $id : 0;
    return $this->jpDirectionId > 0 ? $this->jpDirectionId : NULL;
  }

  /**
   * Возвращает названия месяцев (полные и короткие) из PulsContextService.
   *
   * @return array{full: array<int, string>, short: array<int, string>}
   */
  public function getMonthLabels(): array {
    return [
      'full' => $this->contextService->getMonthLabels(),
      'short' => $this->contextService->getShortMonthLabels(),
    ];
  }

  /**
   * Возвращает помесячные план и факт отгрузки в рублях по предприятию за год.
   *
   * @return array<int, array{plan: float, fact: float}>
   */
  public function getMonthlyShipSeries(object $company, int $year): array {
    return $this->getMonthlyShipSeriesWithMeta($company, $year)['series'];
  }

  /**
   * Возвращает помесячные план и факт отгрузки с метаданными об использованных источниках.
   *
   * @param array<int, string> $record_types
   *   Типы записей для выборки ('plan', 'fact').
   *
   * @return array{
   *   series: array<int, array{plan: float, fact: float}>,
   *   plan_sources: array<int, string>,
   *   fact_sources: array<int, string>,
   * }
   */
  public function getMonthlyShipSeriesWithMeta(object $company, int $year, array $record_types = ['plan', 'fact']): array {
    $series = $this->initMonthlySeries();
    $code = (string) $company->code;
    $safe_types = array_values(array_intersect(['plan', 'fact'], $record_types)) ?: ['plan', 'fact'];

    if ($code === 'jp') {
      $st = $this->getCompanyByCode('st');
      $dir_id = $this->getJpDirectionId();
      if ($st && $dir_id) {
        $series = $this->getKpiMonthlySeries(
          'manual.ship_by_directions',
          (int) $st->id,
          $year,
          'value_money',
          $dir_id,
          'direction',
          '',
          $safe_types,
        );
      }
      return [
        'series' => $series,
        'plan_sources' => in_array('plan', $safe_types, TRUE) && $this->hasNonZeroSeriesType($series, 'plan') ? ['manual'] : [],
        'fact_sources' => in_array('fact', $safe_types, TRUE) && $this->hasNonZeroSeriesType($series, 'fact') ? ['manual'] : [],
      ];
    }

    if ($code === 'gk') {
      $plan_sources = [];
      $fact_sources = [];
      // На уровне ГК отгрузка по месяцам суммируется по дочерним предприятиям.
      foreach ($this->getHoldingEnterprises() as $ent) {
        $sub = $this->getMonthlyShipSeriesWithMeta($ent, $year, $safe_types);
        foreach ($sub['series'] as $m => $pair) {
          $series[$m]['plan'] += $pair['plan'];
          $series[$m]['fact'] += $pair['fact'];
        }
        $plan_sources = array_merge($plan_sources, $sub['plan_sources']);
        $fact_sources = array_merge($fact_sources, $sub['fact_sources']);
      }
      return [
        'series' => $series,
        'plan_sources' => array_values(array_unique($plan_sources)),
        'fact_sources' => array_values(array_unique($fact_sources)),
      ];
    }

    $from = sprintf('%04d-01-01', $year);
    $to = sprintf('%04d-12-31', $year);

    $rows = $this->database->query(
      "SELECT MONTH(record_date) AS m, source_system, record_type, is_manual, SUM(amount) AS total
       FROM {puls_trade_production}
       WHERE company_id = :cid
         AND domain = 'ship'
         AND record_type IN (:rtypes[])
         AND record_date <> ''
         AND record_date BETWEEN :d_from AND :d_to
       GROUP BY MONTH(record_date), source_system, record_type, is_manual",
      [
        ':cid' => (int) $company->id,
        ':rtypes[]' => $safe_types,
        ':d_from' => $from,
        ':d_to' => $to,
      ],
    )->fetchAll();

    $by_source = [];
    $origin_by_source = [];
    foreach ($rows as $row) {
      $m = (int) $row->m;
      if ($m < 1 || $m > 12) {
        continue;
      }
      $src = (string) $row->source_system;
      $rt = (string) $row->record_type;
      $val = (float) $row->total;
      $by_source[$rt][$src][$m] = ($by_source[$rt][$src][$m] ?? 0.0) + $val;
      if (abs($val) > 0.0001) {
        $origin = !empty($row->is_manual) ? 'manual' : $src;
        $origin_by_source[$rt][$src][$origin] = TRUE;
      }
    }

    $fact_order = $code === 'td' ? ['erp', 'buh'] : ['buh', 'erp'];
    $plan_order = $code === 'ah' || $code === 'td' ? ['erp', 'buh'] : ['buh', 'erp'];
    $sources_meta = ['plan' => [], 'fact' => []];

    foreach (['fact' => $fact_order, 'plan' => $plan_order] as $type => $sources) {
      $picked = [];
      $picked_src = NULL;
      foreach ($sources as $src) {
        if (!empty($by_source[$type][$src])) {
          $picked = $by_source[$type][$src];
          $picked_src = $src;
          break;
        }
      }
      foreach ($picked as $m => $val) {
        $series[$m][$type] = $val;
      }
      if ($picked_src !== NULL && !empty($origin_by_source[$type][$picked_src])) {
        $sources_meta[$type] = array_keys($origin_by_source[$type][$picked_src]);
      }
    }

    return [
      'series' => $series,
      'plan_sources' => $sources_meta['plan'],
      'fact_sources' => $sources_meta['fact'],
    ];
  }

  /**
   * Возвращает помесячные план и факт поступления ДС в рублях за год.
   *
   * @return array<int, array{plan: float, fact: float}>
   */
  public function getMonthlyCashIncomeSeries(object $company, int $year): array {
    return $this->getMonthlyCashIncomeSeriesWithMeta($company, $year)['series'];
  }

  /**
   * Возвращает помесячные план и факт поступления ДС с метаданными об источниках.
   *
   * @param array<int, string> $record_types
   *   Типы записей для выборки ('plan', 'fact').
   *
   * @return array{
   *   series: array<int, array{plan: float, fact: float}>,
   *   plan_sources: array<int, string>,
   *   fact_sources: array<int, string>,
   * }
   */
  public function getMonthlyCashIncomeSeriesWithMeta(object $company, int $year, array $record_types = ['plan', 'fact']): array {
    $series = $this->initMonthlySeries();
    $code = (string) $company->code;
    $safe_types = array_values(array_intersect(['plan', 'fact'], $record_types)) ?: ['plan', 'fact'];

    if ($code === 'jp') {
      $st = $this->getCompanyByCode('st');
      $dir_id = $this->getJpDirectionId();
      if ($st && $dir_id) {
        $series = $this->getKpiMonthlySeries(
          'manual.cash_income_by_directions',
          (int) $st->id,
          $year,
          'value_money',
          $dir_id,
          'direction',
          '',
          $safe_types,
        );
      }
      return [
        'series' => $series,
        'plan_sources' => in_array('plan', $safe_types, TRUE) && $this->hasNonZeroSeriesType($series, 'plan') ? ['manual'] : [],
        'fact_sources' => in_array('fact', $safe_types, TRUE) && $this->hasNonZeroSeriesType($series, 'fact') ? ['manual'] : [],
      ];
    }

    if ($code === 'gk') {
      $plan_sources = [];
      $fact_sources = [];
      foreach ($this->getHoldingEnterprises() as $ent) {
        $sub = $this->getMonthlyCashIncomeSeriesWithMeta($ent, $year, $safe_types);
        foreach ($sub['series'] as $m => $pair) {
          $series[$m]['plan'] += $pair['plan'];
          $series[$m]['fact'] += $pair['fact'];
        }
        $plan_sources = array_merge($plan_sources, $sub['plan_sources']);
        $fact_sources = array_merge($fact_sources, $sub['fact_sources']);
      }
      return [
        'series' => $series,
        'plan_sources' => array_values(array_unique($plan_sources)),
        'fact_sources' => array_values(array_unique($fact_sources)),
      ];
    }

    $from = sprintf('%04d-01-01', $year);
    $to = sprintf('%04d-12-31', $year);

    $rows = $this->database->query(
      "SELECT MONTH(record_date) AS m, source_system, record_type, is_manual, SUM(amount) AS total
       FROM {puls_cash_flow}
       WHERE company_id = :cid
         AND flow_dir = 'in'
         AND record_type IN (:rtypes[])
         AND record_date <> ''
         AND record_date BETWEEN :d_from AND :d_to
       GROUP BY MONTH(record_date), source_system, record_type, is_manual",
      [
        ':cid' => (int) $company->id,
        ':rtypes[]' => $safe_types,
        ':d_from' => $from,
        ':d_to' => $to,
      ],
    )->fetchAll();

    $sources_meta = ['plan' => [], 'fact' => []];
    foreach ($rows as $row) {
      $m = (int) $row->m;
      $rt = (string) $row->record_type;
      $val = (float) $row->total;
      if ($m >= 1 && $m <= 12 && ($rt === 'plan' || $rt === 'fact')) {
        $series[$m][$rt] += $val;
        if (abs($val) > 0.0001) {
          $origin = !empty($row->is_manual) ? 'manual' : (string) $row->source_system;
          $sources_meta[$rt][$origin] = TRUE;
        }
      }
    }

    return [
      'series' => $series,
      'plan_sources' => array_keys($sources_meta['plan']),
      'fact_sources' => array_keys($sources_meta['fact']),
    ];
  }

  /**
   * Возвращает помесячный план и факт по метрике из puls_kpi_metric за год.
   *
   * @param array<int, string> $record_types
   *
   * @return array<int, array{plan: float, fact: float}>
   */
  public function getKpiMonthlySeries(
    string $metric_code,
    int $company_id,
    int $year,
    string $field = 'value_money',
    int $dimension_id = 0,
    ?string $dimension_type = NULL,
    string $sub_key = '',
    array $record_types = ['plan', 'fact'],
  ): array {
    $series = $this->initMonthlySeries();
    $allowed_fields = ['value_money', 'value_money_extra', 'value_units'];
    $safe_field = in_array($field, $allowed_fields, TRUE) ? $field : 'value_money';
    $safe_types = array_values(array_intersect(['plan', 'fact'], $record_types)) ?: ['plan', 'fact'];

    $query = $this->database->select('puls_kpi_metric', 'm')
      ->condition('m.metric_code', $metric_code)
      ->condition('m.company_id', $company_id)
      ->condition('m.dimension_id', $dimension_id)
      ->condition('m.record_type', $safe_types, 'IN')
      ->condition('m.period_date', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)], 'BETWEEN');

    if ($dimension_type !== NULL) {
      $query->condition('m.dimension_type', $dimension_type);
    }
    if ($sub_key !== '') {
      $query->condition('m.sub_key', $sub_key);
    }

    $query->addExpression('MONTH(m.period_date)', 'month_num');
    $query->addField('m', 'record_type');
    $query->addExpression('SUM(m.' . $safe_field . ')', 'total');
    $query->groupBy('month_num');
    $query->groupBy('m.record_type');

    foreach ($query->execute() as $row) {
      $m = (int) $row->month_num;
      $rt = (string) $row->record_type;
      if ($m >= 1 && $m <= 12 && ($rt === 'plan' || $rt === 'fact')) {
        $series[$m][$rt] = (float) $row->total;
      }
    }

    return $series;
  }

  /**
   * Возвращает дельту ДС/отгрузок YTD (сумма с 1 по $month включительно).
   *
   * @param array<int, array{plan: float, fact: float}> $series
   *
   * @return array{plan: float, fact: float}
   */
  public function sumYtd(array $series, int $month): array {
    $plan = 0.0;
    $fact = 0.0;
    for ($m = 1; $m <= min(12, max(1, $month)); $m++) {
      $plan += (float) ($series[$m]['plan'] ?? 0.0);
      $fact += (float) ($series[$m]['fact'] ?? 0.0);
    }
    return ['plan' => $plan, 'fact' => $fact];
  }

  /**
   * Масштабирует помесячный массив [1..12] в миллионы (или иные единицы).
   *
   * @param array<int, array{plan: float, fact: float}> $series
   *
   * @return array{plan: array<int, float>, fact: array<int, float>}
   */
  public function toScaledPair(array $series, float $divisor = 1000000.0, int $decimals = 2, ?int $zero_fact_after_month = NULL): array {
    $plan = [];
    $fact = [];
    for ($m = 1; $m <= 12; $m++) {
      $plan[] = round(((float) ($series[$m]['plan'] ?? 0.0)) / $divisor, $decimals);
      $raw_fact = (float) ($series[$m]['fact'] ?? 0.0);
      $fact[] = ($zero_fact_after_month !== NULL && $m > $zero_fact_after_month && $raw_fact == 0.0)
        ? 0.0
        : round($raw_fact / $divisor, $decimals);
    }
    return ['plan' => $plan, 'fact' => $fact];
  }

  /**
   * Формирует стандартную таблицу план-факта для переключателя «Таблица» и экспорта XLSX.
   *
   * @param array<int, string> $labels
   * @param array<int, float|int> $plan
   * @param array<int, float|int> $fact
   *
   * @return array<string, mixed>
   */
  public function buildPlanFactTable(array $labels, array $plan, array $fact, string $first_col = 'Период / статья', string $unit = 'млн ₽', int $decimals = 2): array {
    $rows = [];
    $sum_plan = 0.0;
    $sum_fact = 0.0;
    foreach (array_values($labels) as $idx => $label) {
      $p = (float) ($plan[$idx] ?? 0.0);
      $f = (float) ($fact[$idx] ?? 0.0);
      $sum_plan += $p;
      $sum_fact += $f;
      $diff = $f - $p;
      $pct = $this->calcPercent($f, $p);
      $rows[] = [
        'label' => (string) $label,
        'plan' => $p,
        'fact' => $f,
        'diff' => $diff,
        'pct' => $pct,
        'cells' => [
          (string) $label,
          $this->formatNumber($p, $decimals),
          $this->formatNumber($f, $decimals),
          ($diff > 0 ? '+' : '') . $this->formatNumber($diff, $decimals),
          $pct !== NULL ? $this->formatNumber($pct, 1) . '%' : '—',
        ],
      ];
    }

    $sum_diff = $sum_fact - $sum_plan;
    $sum_pct = $this->calcPercent($sum_fact, $sum_plan);
    $total_row = [
      'label' => 'Итого',
      'plan' => $sum_plan,
      'fact' => $sum_fact,
      'diff' => $sum_diff,
      'pct' => $sum_pct,
      'is_total' => TRUE,
      'cells' => [
        'Итого',
        $this->formatNumber($sum_plan, $decimals),
        $this->formatNumber($sum_fact, $decimals),
        ($sum_diff > 0 ? '+' : '') . $this->formatNumber($sum_diff, $decimals),
        $sum_pct !== NULL ? $this->formatNumber($sum_pct, 1) . '%' : '—',
      ],
    ];

    return [
      'headers' => [$first_col, 'План, ' . $unit, 'Факт, ' . $unit, 'Откл., ' . $unit, 'Вып., %'],
      'rows' => array_merge($rows, [$total_row]),
      'export_rows' => array_map(
        static fn(array $r): array => ['cells' => $r['cells'], 'is_group' => !empty($r['is_total'])],
        array_merge($rows, [$total_row]),
      ),
    ];
  }

  /**
   * Формирует матричную таблицу сравнения сезонов год к году (месяцы × годы).
   *
   * @param array<int, string> $labels
   * @param array<int, array<int, float>> $yearly_series
   *   Ключи — годы, значения — 0..11 масштабированных значений.
   *
   * @return array<string, mixed>
   */
  public function buildSeasonMatrixTable(array $labels, array $yearly_series, string $unit = 'млн ₽', int $decimals = 2): array {
    $years = array_keys($yearly_series);
    $headers = [$unit !== '' ? 'Месяц (' . $unit . ')' : 'Месяц'];
    foreach ($years as $yr) {
      $headers[] = (string) $yr . ' г.';
    }

    $rows = [];
    $totals = array_fill_keys($years, 0.0);
    foreach (array_values($labels) as $idx => $label) {
      $cells = [(string) $label];
      foreach ($years as $yr) {
        $val = (float) ($yearly_series[$yr][$idx] ?? 0.0);
        $totals[$yr] += $val;
        $cells[] = $this->formatNumber($val, $decimals);
      }
      $rows[] = ['cells' => $cells, 'is_group' => FALSE];
    }

    $total_cells = ['Итого за год'];
    foreach ($years as $yr) {
      $total_cells[] = $this->formatNumber($totals[$yr], $decimals);
    }
    $rows[] = ['cells' => $total_cells, 'is_group' => TRUE];

    return [
      'headers' => $headers,
      'rows' => $rows,
    ];
  }

  /**
   * Проверяет, содержит ли числовой ряд хотя бы одно ненулевое значение.
   */
  public function hasNonZeroValues(array ...$series_list): bool {
    foreach ($series_list as $series) {
      foreach ($series as $val) {
        if (abs((float) $val) > 0.0001) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Рассчитывает процент выполнения плана.
   */
  public function calcPercent(float $fact, float $plan): ?float {
    if (abs($plan) < 0.0001) {
      return NULL;
    }
    return round(($fact / $plan) * 100, 1);
  }

  /**
   * Форматирует число в русском стиле (пробел между разрядами, запятая).
   */
  public function formatNumber(float $value, int $decimals = 2): string {
    return number_format($value, $decimals, ',', ' ');
  }

  /**
   * Сокращает длинные расшифровки ОПФ контрагентов до общепринятых аббревиатур без обрезки названия.
   */
  public function shortenOrganizationName(string $name): string {
    $clean = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);
    if ($clean === '') {
      return '';
    }

    // Пары [шаблон, аббревиатура] от наиболее длинных фраз к коротким (с учётом регистра и частых опечаток).
    $w = '[^\s»"\'),.]*';
    $patterns = [
      "индивидуальн{$w}\\s+предпр[еи]н[ие]мател{$w}\\s+глав{$w}\\s+крестьянск{$w}\\s*\\(?\\s*фермерск{$w}\\s*\\)?\\s*хозяйств{$w}" => 'ИП ГКФХ',
      "глав{$w}\\s+крестьянск{$w}\\s*\\(?\\s*фермерск{$w}\\s*\\)?\\s*хозяйств{$w}" => 'ГКФХ',
      "крестьянск{$w}(?:[-\\s]+|\\s*\\(\\s*)фермерск{$w}\\s*\\)?\\s*хозяйств{$w}" => 'КФХ',
      "государственн{$w}\\s+унитарн{$w}\\s+сельскохозяйственн{$w}\\s+предприяти{$w}" => 'ГУСП',
      "федеральн{$w}\\s+государственн{$w}\\s+бюджетн{$w}\\s+научн{$w}\\s+учреждени{$w}" => 'ФГБНУ',
      "федеральн{$w}\\s+государственн{$w}\\s+бюджетн{$w}\\s+образовательн{$w}\\s+учреждени{$w}" => 'ФГБОУ',
      "федеральн{$w}\\s+государственн{$w}\\s+бюджетн{$w}\\s+учреждени{$w}" => 'ФГБУ',
      "федеральн{$w}\\s+государственн{$w}\\s+унитарн{$w}\\s+предприяти{$w}" => 'ФГУП',
      "федеральн{$w}\\s+каз[её]н+{$w}\\s+учреждени{$w}" => 'ФКУ',
      "государственн{$w}\\s+бюджетн{$w}\\s+учреждени{$w}" => 'ГБУ',
      "государственн{$w}\\s+унитарн{$w}\\s+предприяти{$w}" => 'ГУП',
      "муниципальн{$w}\\s+бюджетн{$w}\\s+учреждени{$w}" => 'МБУ',
      "муниципальн{$w}\\s+унитарн{$w}\\s+предприяти{$w}" => 'МУП',
      "сельскохозяйственн{$w}\\s+производственн{$w}\\s+кооператив{$w}" => 'СПК',
      "сельскохозяйственн{$w}\\s+закрыт{$w}\\s+акционерн{$w}\\s+об[щш]еств{$w}" => 'СЗАО',
      "сельскохозяйственн{$w}\\s+открыт{$w}\\s+акционерн{$w}\\s+об[щш]еств{$w}" => 'СОАО',
      "сельскохозяйственн{$w}\\s+акционерн{$w}\\s+об[щш]еств{$w}" => 'САО',
      "сельскохозяйственн{$w}\\s+предприяти{$w}" => 'СХП',
      "сельскохозяйственн{$w}\\s+артел{$w}" => 'СХА',
      "об[щш]еств{$w}\\s+с\\s+огр[ао]нич[еи]н+{$w}\\s+ответ?с?т?вен+{$w}" => 'ООО',
      "об[щш]еств{$w}\\s+с\\s+дополнительн{$w}\\s+ответ?с?т?вен+{$w}" => 'ОДО',
      "товариществ{$w}\\s+с\\s+огр[ао]нич[еи]н+{$w}\\s+ответ?с?т?вен+{$w}" => 'ТОО',
      "публичн{$w}\\s+акционерн{$w}\\s+об[щш]еств{$w}" => 'ПАО',
      "непубличн{$w}\\s+акционерн{$w}\\s+об[щш]еств{$w}" => 'НАО',
      "закрыт{$w}\\s+акционерн{$w}\\s+об[щш]еств{$w}" => 'ЗАО',
      "открыт{$w}\\s+акционерн{$w}\\s+об[щш]еств{$w}" => 'ОАО',
      "акционерн{$w}\\s+об[щш]еств{$w}" => 'АО',
      "индивидуальн{$w}\\s+предпр[еи]н[ие]мател{$w}" => 'ИП',
      "производственн{$w}\\s+кооператив{$w}" => 'ПК',
      "потребительск{$w}\\s+об[щш]еств{$w}" => 'ПО',
      "частн{$w}\\s+унитарн{$w}\\s+предприяти{$w}" => 'ЧУП',
      "автономн{$w}\\s+некоммерческ{$w}\\s+организаци{$w}" => 'АНО',
      "некоммерческ{$w}\\s+партн[её]рств{$w}" => 'НП',
      "унитарн{$w}\\s+предприяти{$w}" => 'УП',
    ];

    foreach ($patterns as $regex => $abbr) {
      $clean = preg_replace('/(?<=^|[\s«"\'(,])' . $regex . '(?=$|[\s»"\'),.])/iu', $abbr, $clean) ?? $clean;
    }

    return $clean;
  }

  /**
   * Проверяет, есть ли ненулевые значения в конкретном ключе ('plan'|'fact') помесячной серии.
   *
   * @param array<int, array{plan: float, fact: float}> $series
   */
  private function hasNonZeroSeriesType(array $series, string $type): bool {
    foreach ($series as $pair) {
      if (abs((float) ($pair[$type] ?? 0.0)) > 0.0001) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Инициализирует пустой массив месяцев 1..12.
   *
   * @return array<int, array{plan: float, fact: float}>
   */
  private function initMonthlySeries(): array {
    $series = [];
    for ($m = 1; $m <= 12; $m++) {
      $series[$m] = ['plan' => 0.0, 'fact' => 0.0];
    }
    return $series;
  }

}
