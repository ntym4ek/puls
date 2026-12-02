<?php

declare(strict_types=1);

namespace Drupal\puls_lineage\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\puls_core\Registry\SectionRegistry;
use Drupal\puls_core\Registry\WidgetRegistry;
use Drupal\puls_core\Section\SectionBuilderManager;
use Drupal\puls_lineage\Analyzer\ImportLineageMap;
use Drupal\puls_lineage\Analyzer\SourceBreakdownBuilder;
use Drupal\puls_lineage\Analyzer\SqlQueryAnalyzer;
use Drupal\puls_lineage\Trace\SqlTraceCollector;
use Drupal\puls_storage\Repository\CompanyRepository;
use Drupal\puls_widgets\Manual\ManualMetricGridService;

//<editor-fold defaultstate="collapsed" desc="Описание: главный сервис инспекции происхождения данных виджета">
// Назначение: оркестрирует полный цикл диагностики конкретного виджета в выбранном контексте
// (компания + период + query-фильтры страницы):
// 1) Изолированно запускает SectionBuilder только для одного виджета под SqlTraceCollector;
// 2) Через SqlQueryAnalyzer определяет таблицы БД, селекторы и число возвращённых строк;
// 3) Извлекает PHP-стек и PHPDoc-комментарии методов (ReflectionMethod);
// 4) Выявляет подмены компаний (jp -> st, gk -> ah), внешние API (ЦБ РФ) и ветки fallback;
// 5) Проверяет схему ручного ввода и наличие защищённых ручных строк (is_manual = 1 / manual);
// 6) Через ImportLineageMap находит потоки 1С, реальные файлы в puls_import_log и очередь;
// 7) Формирует структурированный JSON и готовую Markdown-сводку для копирования.
//</editor-fold>

/**
 * Главный фасад сбора диагностики Data Lineage по виджету портала Puls.
 */
final class WidgetLineageInspector {

  public function __construct(
    private readonly SqlTraceCollector $sqlTracer,
    private readonly SqlQueryAnalyzer $sqlAnalyzer,
    private readonly ImportLineageMap $importMap,
    private readonly SourceBreakdownBuilder $sourceBreakdown,
    private readonly WidgetRegistry $widgetRegistry,
    private readonly SectionRegistry $sectionRegistry,
    private readonly SectionBuilderManager $sectionBuilderManager,
    private readonly CompanyRepository $companyRepository,
    private readonly ManualMetricGridService $manualGridService,
    private readonly Connection $database,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * Выполняет полную диагностику происхождения данных виджета.
   *
   * @param array<string, mixed> $period
   *
   * @return array<string, mixed>
   */
  public function inspect(string $widget_id, object $company, array $period): array {
    $t0 = microtime(TRUE);
    $widget = $this->widgetRegistry->get($widget_id);
    if ($widget === NULL) {
      throw new \InvalidArgumentException('Виджет не найден в WidgetRegistry: ' . $widget_id);
    }

    $section_id = (string) ($widget['section'] ?? '');
    $section_def = $this->sectionRegistry->get($section_id) ?? ['id' => $section_id, 'title' => $section_id];
    $builder = $this->sectionBuilderManager->getBuilder($section_id);
    if ($builder === NULL) {
      throw new \RuntimeException(sprintf('Для секции "%s" не зарегистрирован SectionBuilder.', $section_id));
    }

    $builder_context = [
      'section' => $section_def,
      'company' => $company,
      'allowed_companies' => [(int) $company->id => $company],
      'period' => $period,
      'widgets' => [$widget_id => $widget],
      'account' => $this->currentUser->getAccount(),
    ];

    // Запускаем сборку виджета под перехватом SQL; отключаем события в finally при любом исходе.
    $build = [];
    $this->sqlTracer->start();
    try {
      $build = $builder->build($builder_context);
    }
    finally {
      $raw_entries = $this->sqlTracer->stop();
    }

    $analyzed = $this->sqlAnalyzer->analyze($raw_entries);
    $code_chain = $this->buildCodeChain($analyzed['queries']);
    $effective_companies = $this->resolveEffectiveCompanies($company, $analyzed['selectors']['company_ids'] ?? []);
    $effective_codes = array_values(array_unique(array_filter(array_column($effective_companies['items'], 'code'))));
    if ($effective_codes === []) {
      $effective_codes = [(string) $company->code];
    }
    $effective_ids = array_values(array_unique(array_filter(array_map('intval', array_column($effective_companies['items'], 'id')))));
    if ($effective_ids === []) {
      $effective_ids = [(int) $company->id];
    }

    $external_apis = $this->detectExternalApis($code_chain);
    $manual_schema = $this->resolveManualSchema($widget_id, $company, $effective_companies, $period);
    $manual_info = $this->inspectManualSources($widget_id, $widget, $company, $effective_companies, $period, $analyzed, $manual_schema);
    $streams = $this->importMap->matchStreams($analyzed['fact_tables'], $analyzed['dictionary_tables'], $effective_codes);
    $source_breakdown = $this->sourceBreakdown->build(
      $analyzed,
      $effective_ids,
      $effective_codes,
      $period,
      $manual_schema,
      !empty($widget['editable']),
    );
    $card_data_source = is_array($build) ? $this->extractCardDataSource($build, $widget_id) : NULL;

    // Отмечаем наличие пустых запросов и проверяем сработал ли fallback на другой источник/таблицу.
    $empty_probes = 0;
    $non_empty_probes = 0;
    $empty_signatures = [];
    $non_empty_signatures = [];
    foreach ($analyzed['queries'] as $q) {
      $sig_parts = [
        implode(',', $q['primary_tables'] ?? []),
        implode(',', $q['selectors']['metric_code'] ?? []),
        implode(',', $q['selectors']['domain'] ?? []),
        implode(',', $q['selectors']['source_system'] ?? []),
      ];
      $sig = implode('|', $sig_parts);
      if ($q['row_count'] === 0) {
        $empty_probes++;
        $empty_signatures[$sig] = TRUE;
      }
      elseif ($q['row_count'] !== NULL && $q['row_count'] > 0) {
        $non_empty_probes++;
        $non_empty_signatures[$sig] = TRUE;
      }
    }
    $has_fallback = $empty_signatures !== []
      && $non_empty_signatures !== []
      && array_diff_key($empty_signatures, $non_empty_signatures) !== [];

    $year = (int) ($period['year'] ?? date('Y'));
    $month = (int) ($period['month'] ?? date('n'));

    $report = [
      'widget' => [
        'id' => $widget_id,
        'title' => (string) ($widget['title'] ?? $widget_id),
        'section_id' => $section_id,
        'section_title' => (string) ($section_def['title'] ?? $section_id),
        'archetype' => (string) ($widget['archetype'] ?? ''),
        'editable' => !empty($widget['editable']),
        'sensitive' => !empty($widget['sensitive']),
        'company_codes' => $widget['company_codes'] ?? [],
        'lineage_note' => (string) ($widget['lineage_note'] ?? ''),
      ],
      'context' => [
        'requested_company' => [
          'id' => (int) $company->id,
          'code' => (string) $company->code,
          'name' => (string) ($company->short_name ?: $company->name),
        ],
        'effective_companies' => $effective_companies['items'],
        'delegation_note' => $effective_companies['note'],
        'year' => $year,
        'month' => $month,
        'period_label' => sprintf('%02d.%d', $month, $year),
        'trace_ms' => round((microtime(TRUE) - $t0) * 1000, 1),
        'query_count' => count($analyzed['queries']),
        'empty_probes' => $empty_probes,
        'non_empty_probes' => $non_empty_probes,
        'has_fallback' => $has_fallback,
      ],
      'card_data_source' => $card_data_source,
      'source_breakdown' => $source_breakdown,
      'code_chain' => $code_chain,
      'fact_tables' => $analyzed['fact_tables'],
      'dictionary_tables' => $analyzed['dictionary_tables'],
      'manual' => $manual_info,
      'external_apis' => $external_apis,
      'streams' => $streams,
      'queries' => $this->formatQueriesForOutput($analyzed['queries']),
    ];

    $report['markdown_report'] = $this->buildMarkdownReport($report);
    return $report;
  }

  /**
   * Собирает уникальную цепочку PHP-классов/методов с путями и PHPDoc-описаниями.
   *
   * @param array<int, array<string, mixed>> $queries
   *
   * @return array<int, array<string, mixed>>
   */
  private function buildCodeChain(array $queries): array {
    $app_root = defined('DRUPAL_ROOT') ? str_replace('\\', '/', DRUPAL_ROOT) . '/' : '';
    $nodes = [];

    foreach ($queries as $q) {
      foreach ($q['stack'] ?? [] as $frame) {
        $class = (string) ($frame['class'] ?? '');
        $method = (string) ($frame['method'] ?? '');
        if ($class === '' || $method === '') {
          continue;
        }
        $key = $class . '::' . $method;
        if (isset($nodes[$key])) {
          continue;
        }

        // Показываем файл и стартовую строку определения самого метода (а не строку вызова из стека).
        $file = str_replace('\\', '/', (string) ($frame['file'] ?? ''));
        $line = (int) ($frame['line'] ?? 0);
        if (class_exists($class) && method_exists($class, $method)) {
          try {
            $ref = new \ReflectionMethod($class, $method);
            $ref_file = $ref->getFileName();
            if ($ref_file !== FALSE) {
              $file = str_replace('\\', '/', $ref_file);
              $line = (int) $ref->getStartLine();
            }
          }
          catch (\Throwable) {
            // Используем данные кадра стека при ошибке Reflection.
          }
        }
        if ($app_root !== '' && str_starts_with($file, $app_root)) {
          $file = substr($file, strlen($app_root));
        }

        $short_class = substr($class, (int) strrpos($class, '\\') + 1);
        $nodes[$key] = [
          'class' => $class,
          'short_class' => $short_class,
          'method' => $method,
          'role' => $this->detectClassRole($class),
          'file' => $file,
          'line' => $line,
          'doc' => $this->extractMethodSummary($class, $method),
        ];
      }
    }

    return array_values($nodes);
  }

  /**
   * Классифицирует архитектурную роль PHP-класса в цепочке построения виджета.
   */
  private function detectClassRole(string $class): string {
    if (str_contains($class, '\\Section\\')) {
      return 'Построитель секции';
    }
    if (str_ends_with($class, 'QueryHelper')) {
      return 'Общий helper запросов';
    }
    if (str_contains($class, '\\Service\\')) {
      return 'Сервис данных';
    }
    if (str_contains($class, '\\Repository\\')) {
      return 'Репозиторий';
    }
    return 'Модуль портала';
  }

  /**
   * Извлекает человекочитаемое описание метода из PHPDoc (без @param/@return и служебных тегов).
   */
  private function extractMethodSummary(string $class, string $method): string {
    if (!class_exists($class) || !method_exists($class, $method)) {
      return '';
    }
    try {
      $ref = new \ReflectionMethod($class, $method);
      $doc = $ref->getDocComment();
      if ($doc === FALSE) {
        return '';
      }
      $lines = [];
      foreach (explode("\n", $doc) as $raw) {
        $line = trim($raw);
        $line = preg_replace('/^\/\*\*?|\*\/$/', '', $line) ?? $line;
        $line = ltrim(trim($line), '* ');
        if ($line === '' || str_starts_with($line, '{@inheritdoc}')) {
          continue;
        }
        // Прекращаем чтение на первой PHPDoc-аннотации (@param, @return и т.п.).
        if (str_starts_with($line, '@')) {
          break;
        }
        $lines[] = $line;
      }
      return implode(' ', $lines);
    }
    catch (\Throwable) {
      return '';
    }
  }

  /**
   * Резолвит фактические company_id из SQL и поясняет подмены бизнес-контекста (jp -> st, gk -> ah).
   *
   * @param array<int, int|string> $sql_company_ids
   *
   * @return array{items: array<int, array<string, mixed>>, note: string}
   */
  private function resolveEffectiveCompanies(object $requested, array $sql_company_ids): array {
    $req_id = (int) $requested->id;
    $req_code = (string) $requested->code;
    $items = [];
    $codes = [];

    foreach ($sql_company_ids as $cid_raw) {
      $cid = (int) $cid_raw;
      $comp = $this->companyRepository->getById($cid);
      if ($comp) {
        $items[] = [
          'id' => $cid,
          'code' => (string) $comp->code,
          'name' => (string) ($comp->short_name ?: $comp->name),
        ];
        $codes[] = (string) $comp->code;
      }
    }

    $note = '';
    if ($items === []) {
      $note = 'Фильтр по company_id в SQL не использовался (глобальный справочник / реестр без разбивки по компаниям).';
    }
    elseif (count($items) > 1 && $req_code === 'gk') {
      $note = sprintf('Консолидация по ГК: запросы суммируют данные по %d предприятиям (%s).', count($items), implode(', ', $codes));
    }
    elseif (count($items) === 1 && $items[0]['id'] !== $req_id) {
      $note = sprintf(
        'Делегирование контекста: вместо «%s» (%s) фактически читаются данные «%s» (%s).',
        (string) $requested->short_name,
        $req_code,
        $items[0]['name'],
        $items[0]['code'],
      );
    }

    return [
      'items' => $items,
      'note' => $note,
    ];
  }

  /**
   * Определяет наличие обращений к внешним API (например, курсам валют ЦБ РФ).
   *
   * @param array<int, array<string, mixed>> $code_chain
   *
   * @return array<int, array<string, string>>
   */
  private function detectExternalApis(array $code_chain): array {
    $apis = [];
    foreach ($code_chain as $node) {
      if ($node['short_class'] === 'CbrRateService') {
        $apis[] = [
          'name' => 'ЦБ РФ (курсы валют CNY / USD)',
          'endpoint' => 'https://www.cbr.ru/scripts/XML_daily.asp',
          'note' => 'При отсутствии курса на сегодняшнюю дату в puls_currency_rate запрашивается XML ЦБ РФ и кэшируется в БД.',
        ];
        break;
      }
    }
    return $apis;
  }

  /**
   * Извлекает метаданные #data_source из render-массива карточки виджета.
   *
   * @param array<string, mixed> $node
   *
   * @return array<string, mixed>|null
   */
  private function extractCardDataSource(array $node, string $widget_id): ?array {
    if (($node['#theme'] ?? NULL) === 'puls_widget_card' && ($node['#widget_id'] ?? '') === $widget_id) {
      return is_array($node['#data_source'] ?? NULL) ? $node['#data_source'] : NULL;
    }

    foreach ($node as $key => $child) {
      if (is_string($key) && str_starts_with($key, '#')) {
        continue;
      }
      if (is_array($child)) {
        $found = $this->extractCardDataSource($child, $widget_id);
        if ($found !== NULL) {
          return $found;
        }
      }
    }

    return NULL;
  }

  /**
   * Ищет активную схему ручного ввода из Excel для запрашиваемой или эффективной компании.
   *
   * @param array{items: array<int, array<string, mixed>>, note: string} $effective_companies
   * @param array<string, mixed> $period
   *
   * @return array<string, mixed>|null
   */
  private function resolveManualSchema(
    string $widget_id,
    object $requested_company,
    array $effective_companies,
    array $period,
  ): ?array {
    $year = (int) ($period['year'] ?? date('Y'));
    $month = (int) ($period['month'] ?? date('n'));
    $req_id = (int) $requested_company->id;
    $eff_id = count($effective_companies['items']) === 1 ? (int) $effective_companies['items'][0]['id'] : $req_id;

    foreach (array_unique([$req_id, $eff_id]) as $cid) {
      if ($cid > 0) {
        $schema = $this->manualGridService->getGridSchema($widget_id, $cid, $year, $month);
        if ($schema !== NULL) {
          return $schema;
        }
      }
    }

    return NULL;
  }

  /**
   * Проверяет наличие схемы ручного ввода из Excel и фактических ручных записей в БД.
   *
   * @param array<string, mixed> $widget
   * @param array{items: array<int, array<string, mixed>>, note: string} $effective_companies
   * @param array<string, mixed> $period
   * @param array<string, mixed> $analyzed
   * @param array<string, mixed>|null $schema
   *
   * @return array<string, mixed>
   */
  private function inspectManualSources(
    string $widget_id,
    array $widget,
    object $requested_company,
    array $effective_companies,
    array $period,
    array $analyzed,
    ?array $schema = NULL,
  ): array {
    $year = (int) ($period['year'] ?? date('Y'));
    $req_id = (int) $requested_company->id;

    $manual_records = [];
    $company_scope = array_values(array_unique(array_merge([$req_id], array_column($effective_companies['items'], 'id'))));
    $company_scope = array_values(array_filter($company_scope, static fn(int $id): bool => $id > 0));
    $year_from = sprintf('%04d-01-01', $year);
    $year_to = sprintf('%04d-12-31', $year);

    // 1. Проверяем ручные метрики и arbitrary sheet в puls_kpi_metric.
    $kpi_metrics = [];
    foreach ($analyzed['fact_tables'] as $tbl) {
      if ($tbl['table'] === 'puls_kpi_metric') {
        $kpi_metrics = $tbl['selectors']['metric_code'] ?? [];
      }
    }
    if (!empty($schema['sheet_config']['metric_code'])) {
      $kpi_metrics[] = (string) $schema['sheet_config']['metric_code'];
    }
    $kpi_metrics = array_values(array_unique(array_filter($kpi_metrics)));

    if ($kpi_metrics !== [] && $company_scope !== []) {
      $row = $this->database->query(
        "SELECT COUNT(*) AS cnt, MAX(updated_at) AS last_upd
         FROM {puls_kpi_metric}
         WHERE metric_code IN (:codes[])
           AND company_id IN (:cids[])
           AND (source_system = 'manual' OR record_type = 'sheet')
           AND period_date BETWEEN :d_from AND :d_to",
        [
          ':codes[]' => $kpi_metrics,
          ':cids[]' => $company_scope,
          ':d_from' => $year_from,
          ':d_to' => $year_to,
        ],
      )->fetchObject();

      if ($row && (int) $row->cnt > 0) {
        $manual_records[] = [
          'table' => 'puls_kpi_metric',
          'count' => (int) $row->cnt,
          'updated_at' => (int) $row->last_upd,
          'updated_formatted' => $row->last_upd ? date('d.m.Y H:i', (int) $row->last_upd) : '—',
          'note' => 'Ручные метрики (source_system=manual или таблица Excel record_type=sheet) для ' . implode(', ', $kpi_metrics),
        ];
      }
    }

    // 2. Проверяем защищённые от перезаписи 1С строки (is_manual = 1) с учётом фильтров и группировкой по record_type.
    foreach ($analyzed['fact_tables'] as $tbl) {
      $tname = $tbl['table'];
      if (!in_array($tname, ['puls_trade_production', 'puls_cash_flow'], TRUE) || $company_scope === []) {
        continue;
      }

      $selectors = $tbl['selectors'] ?? [];
      $query = $this->database->select($tname, 't')
        ->fields('t', ['record_type'])
        ->condition('t.company_id', $company_scope, 'IN')
        ->condition('t.is_manual', 1)
        ->condition('t.record_date', [$year_from, $year_to], 'BETWEEN');

      if ($tname === 'puls_cash_flow' && !empty($selectors['flow_dir'])) {
        $query->condition('t.flow_dir', $selectors['flow_dir'], 'IN');
      }
      if ($tname === 'puls_trade_production' && !empty($selectors['domain'])) {
        $query->condition('t.domain', $selectors['domain'], 'IN');
      }
      if (!empty($selectors['record_type'])) {
        $query->condition('t.record_type', $selectors['record_type'], 'IN');
      }

      $query->addExpression('COUNT(*)', 'cnt');
      $query->groupBy('t.record_type');

      $parts = [];
      $total_cnt = 0;
      foreach ($query->execute() as $r) {
        $cnt = (int) $r->cnt;
        $total_cnt += $cnt;
        $parts[] = sprintf('%s: %d', (string) $r->record_type, $cnt);
      }

      if ($total_cnt > 0) {
        $manual_records[] = [
          'table' => $tname,
          'count' => $total_cnt,
          'updated_at' => 0,
          'updated_formatted' => '—',
          'note' => 'Защищённые ручные строки (is_manual = 1: ' . implode(', ', $parts) . ') — не перезаписываются при 1С-импорте.',
        ];
      }
    }

    return [
      'editable_flag' => !empty($widget['editable']),
      'has_grid_schema' => $schema !== NULL,
      'supports_sheet' => !empty($schema['supports_sheet']),
      'unit_label' => $schema['unit_label'] ?? NULL,
      'manual_records' => $manual_records,
      'has_manual_data' => $manual_records !== [],
    ];
  }

  /**
   * Готовит список SQL-запросов для передачи на клиент (ограничение объёма и компактный стек).
   *
   * @param array<int, array<string, mixed>> $queries
   *
   * @return array<int, array<string, mixed>>
   */
  private function formatQueriesForOutput(array $queries): array {
    $app_root = defined('DRUPAL_ROOT') ? str_replace('\\', '/', DRUPAL_ROOT) . '/' : '';
    $out = [];

    foreach ($queries as $idx => $q) {
      $stack_labels = [];
      foreach ($q['stack'] ?? [] as $frame) {
        $class = (string) ($frame['class'] ?? '');
        $short = substr($class, (int) strrpos($class, '\\') + 1);
        $file = str_replace('\\', '/', (string) ($frame['file'] ?? ''));
        if ($app_root !== '' && str_starts_with($file, $app_root)) {
          $file = substr($file, strlen($app_root));
        }
        $stack_labels[] = sprintf('%s::%s() (%s:%d)', $short, (string) $frame['method'], $file, (int) $frame['line']);
      }

      $out[] = [
        'index' => $idx + 1,
        'sql' => $q['sql'],
        'elapsed_ms' => $q['elapsed_ms'],
        'row_count' => $q['row_count'],
        'primary_tables' => $q['primary_tables'],
        'joined_tables' => $q['joined_tables'],
        'call_chain' => implode(' -> ', $stack_labels),
      ];
    }

    return $out;
  }

  /**
   * Генерирует готовый Markdown-отчёт для кнопки «Копировать отчёт».
   *
   * @param array<string, mixed> $report
   */
  private function buildMarkdownReport(array $report): string {
    $w = $report['widget'];
    $c = $report['context'];
    $lines = [
      sprintf('### Диагностика виджета `%s` — %s', $w['id'], $w['title']),
      sprintf('- **Раздел:** %s (`%s`), архетип: `%s`', $w['section_title'], $w['section_id'], $w['archetype']),
      sprintf('- **Контекст:** %s (`%s`), период: %s', $c['requested_company']['name'], $c['requested_company']['code'], $c['period_label']),
    ];
    if ($c['delegation_note'] !== '') {
      $lines[] = '- **Маршрутизация контекста:** ' . $c['delegation_note'];
    }
    if (!empty($report['card_data_source']['tooltip_text'])) {
      $lines[] = '- **Источник на карточке:** ' . $report['card_data_source']['tooltip_text'];
    }
    $lines[] = sprintf('- **Трассировка:** %d SQL-запросов за %s мс', $c['query_count'], $c['trace_ms']);
    $lines[] = '';

    if (!empty($report['source_breakdown'])) {
      $lines[] = '#### Разбивка по частям виджета';
      foreach ($report['source_breakdown'] as $sb) {
        $filters = !empty($sb['db_filters']) ? ' [' . implode(', ', $sb['db_filters']) . ']' : '';
        $streams_txt = '';
        if (!empty($sb['streams'])) {
          $st_names = array_map(static fn(array $s): string => $s['id'] . ' (' . $s['mask'] . ')', $sb['streams']);
          $streams_txt = ' | Потоки 1С: ' . implode(', ', $st_names);
        }
        $lines[] = sprintf(
          '- **%s** → **%s** (`%s`%s, записей: %d, %s–%s): %s%s',
          $sb['part_label'],
          $sb['origin_label'],
          $sb['table'],
          $filters,
          $sb['records_count'],
          $sb['date_from'],
          $sb['date_to'],
          $sb['mechanism'],
          $streams_txt,
        );
      }
      $lines[] = '';
    }

    $lines[] = '#### Цепочка кода (PHP)';
    foreach ($report['code_chain'] as $node) {
      $doc = $node['doc'] !== '' ? ' — ' . $node['doc'] : '';
      $lines[] = sprintf('- `%s::%s()` (`%s:%d`)%s', $node['short_class'], $node['method'], $node['file'], $node['line'], $doc);
    }
    $lines[] = '';

    $lines[] = '#### Таблицы БД и селекторы';
    foreach ($report['fact_tables'] as $tbl) {
      $sel_parts = [];
      foreach ($tbl['selectors'] as $k => $vals) {
        if ($vals !== []) {
          $sel_parts[] = $k . '=' . implode('|', $vals);
        }
      }
      $sel_str = $sel_parts !== [] ? ' [' . implode(', ', $sel_parts) . ']' : '';
      $lines[] = sprintf('- `%s` (%d запр., строк: %d)%s', $tbl['table'], $tbl['query_count'], $tbl['total_rows'], $sel_str);
    }
    foreach ($report['dictionary_tables'] as $tbl) {
      $lines[] = sprintf('- Справочник `%s` (%d запр.)', $tbl['table'], $tbl['query_count']);
    }
    $lines[] = '';

    $lines[] = '#### Потоки и последние файлы импорта 1С';
    $all_streams = array_merge($report['streams']['fact_streams'], $report['streams']['dictionary_streams']);
    if ($all_streams === []) {
      $lines[] = '- Потоки 1С-импорта не обнаружены (ручной ввод / вычисляемый показатель).';
    }
    foreach ($all_streams as $st) {
      $lines[] = sprintf('- **%s** (`%s`, `%s`), маска `%s`, обработчик `%s`', $st['title'], $st['id'], $st['queue'], $st['mask'], $st['handler']);
      foreach ($st['recent_logs'] as $log) {
        $lines[] = sprintf('  - `%s` | %s | %s | записей: %d', $log['filename'], $log['created_formatted'], $log['status'], $log['records']);
      }
    }

    if (!empty($report['manual']['has_manual_data'])) {
      $lines[] = '';
      $lines[] = '#### Ручной ввод / перекрытия';
      foreach ($report['manual']['manual_records'] as $mr) {
        $lines[] = sprintf('- `%s`: записей %d (обновлено: %s) — %s', $mr['table'], $mr['count'], $mr['updated_formatted'], $mr['note']);
      }
    }

    return implode("\n", $lines);
  }

}
