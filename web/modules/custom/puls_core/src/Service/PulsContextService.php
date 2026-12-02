<?php

declare(strict_types=1);

namespace Drupal\puls_core\Service;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\puls_core\Access\PulsAccessManager;
use Drupal\puls_storage\Repository\CompanyRepository;
use Symfony\Component\HttpFoundation\RequestStack;

//<editor-fold defaultstate="collapsed" desc="Описание: сервис глобального контекста предприятия и отчётного периода">
// Назначение: единая точка определения текущего выбранного предприятия/контекста (?company=...)
// из белого списка пользователя и расчёта границ сезона с учётом специфики (октябрь для ТД, январь для остальных).
//</editor-fold>

/**
 * Сервис контекста предприятия и отчётного периода портала Puls.
 */
final class PulsContextService {

  private const SESSION_COMPANY_KEY = 'puls_active_company_code';
  private const SESSION_MONTH_KEY = 'puls_active_month';
  private const SESSION_YEAR_KEY = 'puls_active_year';

  private const MONTH_LABELS = [
    1 => 'Январь',
    2 => 'Февраль',
    3 => 'Март',
    4 => 'Апрель',
    5 => 'Май',
    6 => 'Июнь',
    7 => 'Июль',
    8 => 'Август',
    9 => 'Сентябрь',
    10 => 'Октябрь',
    11 => 'Ноябрь',
    12 => 'Декабрь',
  ];

  private const SHORT_MONTH_LABELS = [
    1 => 'Янв',
    2 => 'Фев',
    3 => 'Мар',
    4 => 'Апр',
    5 => 'Май',
    6 => 'Июн',
    7 => 'Июл',
    8 => 'Авг',
    9 => 'Сен',
    10 => 'Окт',
    11 => 'Ноя',
    12 => 'Дек',
  ];

  /**
   * Кэш автоматически определённого последнего закрытого месяца.
   *
   * @var array{year: int, month: int}|null
   */
  private ?array $defaultPeriodCache = NULL;

  public function __construct(
    private readonly RequestStack $requestStack,
    private readonly AccountProxyInterface $currentUser,
    private readonly PulsAccessManager $accessManager,
    private readonly CompanyRepository $companyRepository,
    private readonly \Drupal\Core\Database\Connection $database,
  ) {}

  /**
   * Возвращает объект текущего активного предприятия из числа разрешённых пользователю.
   */
  public function getActiveCompany(): ?object {
    $allowed = $this->accessManager->getAllowedCompanies($this->currentUser);
    if ($allowed === []) {
      return NULL;
    }

    $request = $this->requestStack->getCurrentRequest();
    $requested_code = $request?->query->get('company');

    if (is_string($requested_code) && $requested_code !== '') {
      $found = $this->findAllowedByCode($allowed, $requested_code);
      if ($found) {
        if ($request->hasSession()) {
          $request->getSession()->set(self::SESSION_COMPANY_KEY, $found->code);
        }
        return $found;
      }
    }

    if ($request && $request->hasSession()) {
      $session_code = (string) $request->getSession()->get(self::SESSION_COMPANY_KEY, '');
      if ($session_code !== '') {
        $found = $this->findAllowedByCode($allowed, $session_code);
        if ($found) {
          return $found;
        }
      }
    }

    // По умолчанию предпочитаем Группу компаний (gk), если доступна; иначе первую разрешённую.
    $gk = $this->findAllowedByCode($allowed, 'gk');
    return $gk ?? reset($allowed);
  }

  /**
   * Возвращает выбранный отчётный период (год, месяц, границы YYYY-MM-DD с учётом сезона).
   *
   * @return array<string, mixed>
   */
  public function getActivePeriod(?object $company = NULL): array {
    $request = $this->requestStack->getCurrentRequest();
    $company ??= $this->getActiveCompany();
    $season_start_month = (int) ($company->season_start_month ?? 1);

    // По умолчанию берём последний закрытый отчётный месяц с учётом реальных фактов в БД.
    $default_period = $this->resolveDefaultPeriod();
    $default_month = $default_period['month'];
    $default_year = $default_period['year'];

    $month = (int) ($request?->query->get('month') ?? 0);
    $year = (int) ($request?->query->get('year') ?? 0);

    if ($month >= 1 && $month <= 12 && $request?->hasSession()) {
      $request->getSession()->set(self::SESSION_MONTH_KEY, $month);
    }
    elseif ($request && $request->hasSession()) {
      $month = (int) $request->getSession()->get(self::SESSION_MONTH_KEY, $default_month);
    }
    else {
      $month = $default_month;
    }

    if ($year >= 2020 && $year <= 2035 && $request?->hasSession()) {
      $request->getSession()->set(self::SESSION_YEAR_KEY, $year);
    }
    elseif ($request && $request->hasSession()) {
      $year = (int) $request->getSession()->get(self::SESSION_YEAR_KEY, $default_year);
    }
    else {
      $year = $default_year;
    }

    $season_bounds = $this->calculateSeasonBounds($season_start_month, $year, $month);

    return [
      'year' => $year,
      'month' => $month,
      'season_start_month' => $season_start_month,
      'from_date' => $season_bounds['from_date'],
      'to_date' => $season_bounds['to_date'],
      'end_date' => $season_bounds['end_date'],
      'period_label' => $this->formatPeriodLabel($year, $month),
      'season_label' => $this->formatSeasonLabel($season_start_month, $season_bounds['from_date'], $season_bounds['end_date']),
    ];
  }

  /**
   * Возвращает полные русские названия месяцев (1..12).
   *
   * @return array<int, string>
   */
  public function getMonthLabels(): array {
    return self::MONTH_LABELS;
  }

  /**
   * Возвращает краткие русские названия месяцев (1..12).
   *
   * @return array<int, string>
   */
  public function getShortMonthLabels(): array {
    return self::SHORT_MONTH_LABELS;
  }

  /**
   * Возвращает список доступных годов по данным БД (по убыванию).
   *
   * @return array<int>
   */
  public function getAvailableYears(): array {
    $query = $this->database->select('puls_kpi_metric', 'm');
    $query->addExpression('MIN(YEAR(period_date))', 'min_year');
    $query->addExpression('MAX(YEAR(period_date))', 'max_year');
    $bounds = $query->execute()->fetchAssoc();

    $current_year = (int) date('Y');
    $min_year = (int) ($bounds['min_year'] ?? 0);
    $max_year = (int) ($bounds['max_year'] ?? 0);

    if ($min_year < 2020) {
      $min_year = min(2023, $current_year);
    }
    $max_year = max($max_year, $current_year);

    $years = [];
    for ($y = $max_year; $y >= $min_year; $y--) {
      $years[] = $y;
    }
    return $years;
  }

  /**
   * Форматирует отчётный месяц для UI («Июль 2026»).
   */
  public function formatPeriodLabel(int $year, int $month): string {
    $name = self::MONTH_LABELS[$month] ?? (string) $month;
    return $name . ' ' . $year;
  }

  /**
   * Форматирует строку сезона (например, «Сезон Сен 2025 — Авг 2026»).
   */
  public function formatSeasonLabel(int $season_start_month, string $from_date, string $end_date): string {
    if ($season_start_month === 1) {
      return 'Год ' . substr($from_date, 0, 4);
    }
    $from_m = (int) substr($from_date, 5, 2);
    $from_y = substr($from_date, 0, 4);
    $end_m = (int) substr($end_date, 5, 2);
    $end_y = substr($end_date, 0, 4);
    return sprintf(
      'Сезон %s %s — %s %s',
      self::SHORT_MONTH_LABELS[$from_m] ?? $from_m,
      $from_y,
      self::SHORT_MONTH_LABELS[$end_m] ?? $end_m,
      $end_y,
    );
  }

  /**
   * Определяет последний закрытый отчётный месяц по календарю и фактическим данным в БД.
   *
   * @return array{year: int, month: int}
   */
  private function resolveDefaultPeriod(): array {
    if ($this->defaultPeriodCache !== NULL) {
      return $this->defaultPeriodCache;
    }

    $default_ts = strtotime('first day of previous month');
    $cal_year = (int) date('Y', $default_ts);
    $cal_month = (int) date('n', $default_ts);
    $cal_ym = sprintf('%04d-%02d-01', $cal_year, $cal_month);

    $candidates = [];

    $latest_non_debt = $this->database->select('puls_kpi_metric', 'm')
      ->fields('m', ['period_date'])
      ->condition('record_type', 'fact')
      ->condition('metric_code', 'debt.%', 'NOT LIKE')
      ->orderBy('period_date', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if (is_string($latest_non_debt) && $latest_non_debt !== '') {
      $candidates[] = substr($latest_non_debt, 0, 7) . '-01';
    }

    // Остатки задолженности хранятся на 1-е число месяца, следующего за отчётным.
    $latest_debt = $this->database->select('puls_kpi_metric', 'm')
      ->fields('m', ['period_date'])
      ->condition('record_type', 'fact')
      ->condition('metric_code', 'debt.%', 'LIKE')
      ->orderBy('period_date', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if (is_string($latest_debt) && $latest_debt !== '') {
      $dt = new \DateTimeImmutable($latest_debt);
      $normalized = ((int) $dt->format('j') === 1)
        ? $dt->modify('-1 month')->format('Y-m-01')
        : $dt->format('Y-m-01');
      $candidates[] = $normalized;
    }

    if ($candidates !== []) {
      rsort($candidates);
      $db_latest_ym = $candidates[0];
      if ($db_latest_ym < $cal_ym) {
        return $this->defaultPeriodCache = [
          'year' => (int) substr($db_latest_ym, 0, 4),
          'month' => (int) substr($db_latest_ym, 5, 2),
        ];
      }
    }

    return $this->defaultPeriodCache = [
      'year' => $cal_year,
      'month' => $cal_month,
    ];
  }

  /**
   * Вычисляет границы сезона (YYYY-MM-DD) по стартовому месяцу сезона (1 или 10).
   *
   * @return array{from_date: string, to_date: string, end_date: string}
   */
  public function calculateSeasonBounds(int $start_month, int $year, int $month): array {
    $start_year = $month < $start_month ? $year - 1 : $year;
    $from_ts = gmmktime(0, 0, 0, $start_month, 1, $start_year);
    $to_ts = gmmktime(0, 0, 0, $month + 1, 1, $year);
    $end_ts = gmmktime(0, 0, 0, $start_month, 1, $start_year + 1);

    return [
      'from_date' => gmdate('Y-m-d', $from_ts),
      'to_date' => gmdate('Y-m-d', $to_ts),
      'end_date' => gmdate('Y-m-d', $end_ts),
    ];
  }

  /**
   * Ищет предприятие среди разрешённых по коду.
   *
   * @param array<int, object> $allowed
   */
  private function findAllowedByCode(array $allowed, string $code): ?object {
    foreach ($allowed as $company) {
      if ($company->code === $code) {
        return $company;
      }
    }
    return NULL;
  }

}
