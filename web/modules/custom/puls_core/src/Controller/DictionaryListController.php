<?php

declare(strict_types=1);

namespace Drupal\puls_core\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Url;
use Drupal\puls_storage\Repository\CompanyRepository;
use Drupal\puls_storage\Repository\DictionaryManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

//<editor-fold defaultstate="collapsed" desc="Описание: контроллер просмотра, фильтрации и древовидного отображения справочников">
// Назначение: единый экран администрирования всех 10 справочников портала Puls в оболочке
// проекта с живым и серверным поиском, фильтрацией по предприятию/источнику/статусу/группе,
// сортировкой колонок, пагинацией и древовидным режимом (TreeGrid) для иерархических словарей.
//</editor-fold>

/**
 * Контроллер просмотра и фильтрации справочников портала Puls.
 */
final class DictionaryListController extends ControllerBase {

  /**
   * Подписи источников данных и варианты бейджей base11.
   */
  private const SOURCE_META = [
    'erp' => ['label' => '1С:ERP', 'variant' => 'info'],
    'buh' => ['label' => '1С:БП', 'variant' => 'primary'],
    'manual' => ['label' => 'Ручной', 'variant' => 'warning'],
  ];

  /**
   * Краткие пояснения по назначению каждого справочника.
   */
  private const VOCAB_DESCRIPTIONS = [
    'client' => 'Контрагенты в разрезе предприятий (1С:ERP) с привязкой к группе и региону.',
    'nomenclature' => 'Номенклатура предприятий с артикулами, единицами измерения и видами.',
    'direction' => 'Направления деятельности из 1С и ручного ввода для отчётности и бюджетов.',
    'region' => 'Иерархический справочник регионов продаж и подразделений (до 5 уровней).',
    'warehouse' => 'Склады предприятий из выгрузок 1С:ERP (остатки и движение ТМЦ).',
    'culture' => 'Сельскохозяйственные культуры для регистраций препаратов СЗР.',
    'currency' => 'Валюты для пересчёта закупочных цен и отчётности (код ISO 4217).',
    'outcome_category' => 'Статьи расходов денежных средств из 1С:Бухгалтерии.',
    'bdr_item' => 'Иерархические статьи Бюджета доходов и расходов (2 уровня: группы и статьи).',
    'bdds_item' => 'Иерархические статьи Бюджета движения денежных средств (2 уровня: группы и статьи).',
  ];

  public function __construct(
    private readonly DictionaryManager $dictionaryManager,
    private readonly CompanyRepository $companyRepository,
    private readonly RequestStack $requestStack,
    private readonly PagerManagerInterface $pagerManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('puls_storage.dictionary_manager'),
      $container->get('puls_storage.company_repository'),
      $container->get('request_stack'),
      $container->get('pager.manager'),
    );
  }

  /**
   * Динамический заголовок страницы справочника.
   */
  public function title(string $vocab): string {
    $defs = $this->dictionaryManager->getDefinitions();
    return isset($defs[$vocab]) ? 'Справочник: ' . $defs[$vocab]['label'] : 'Справочники портала Puls';
  }

  /**
   * Отображает навигацию по справочникам, панель фильтров и таблицу/дерево записей.
   *
   * @return array<string, mixed>
   */
  public function listItems(string $vocab = 'direction'): array {
    $defs = $this->dictionaryManager->getDefinitions();
    if (!isset($defs[$vocab])) {
      $vocab = 'direction';
    }
    $def = $defs[$vocab];

    $request = $this->requestStack->getCurrentRequest();
    $query_params = $request ? $request->query->all() : [];

    $search = trim((string) ($query_params['q'] ?? ''));
    $company_id = isset($query_params['company_id']) ? trim((string) $query_params['company_id']) : '';
    $source = trim((string) ($query_params['source'] ?? ''));
    $status = trim((string) ($query_params['status'] ?? ''));
    $name_filter = trim((string) ($query_params['name_filter'] ?? ''));
    $client_group = trim((string) ($query_params['client_group'] ?? ''));
    $nom_type = trim((string) ($query_params['nom_type'] ?? ''));

    if (!$def['has_company']) {
      $company_id = '';
    }
    if (!$def['has_source']) {
      $source = '';
    }
    if (!$def['has_active'] || !in_array($status, ['active', 'inactive'], TRUE)) {
      $status = '';
    }
    if (!in_array($name_filter, ['filled', 'empty'], TRUE)) {
      $name_filter = '';
    }
    if ($vocab !== 'client') {
      $client_group = '';
    }
    if ($vocab !== 'nomenclature') {
      $nom_type = '';
    }

    $view_param = trim((string) ($query_params['view'] ?? ''));
    $view_mode = $def['has_parent']
      ? (in_array($view_param, ['tree', 'flat'], TRUE) ? $view_param : 'tree')
      : 'flat';
    $is_tree = $def['has_parent'] && $view_mode === 'tree';

    $per_page = (int) ($query_params['per_page'] ?? 50);
    if (!in_array($per_page, [25, 50, 100, 200], TRUE)) {
      $per_page = 50;
    }

    $sort = trim((string) ($query_params['sort'] ?? ''));
    $dir = strtolower(trim((string) ($query_params['dir'] ?? 'asc'))) === 'desc' ? 'desc' : 'asc';

    $tabs = [];
    foreach ($defs as $key => $info) {
      $tabs[] = [
        'key' => $key,
        'label' => $info['label'],
        'count' => $this->dictionaryManager->countAll($key),
        'has_parent' => (bool) $info['has_parent'],
        'is_active' => $key === $vocab,
        'url' => Url::fromRoute('puls_core.dictionary_list', ['vocab' => $key])->toString(),
      ];
    }

    $vocab_stats = $this->dictionaryManager->getVocabStats($vocab);
    $companies = $this->companyRepository->getAll(FALSE);

    $company_options = ['' => 'Все предприятия', '0' => 'Общий / не указана'];
    foreach ($companies as $c) {
      $company_options[(string) $c->id] = (string) $c->short_name;
    }

    $source_options = ['' => 'Все источники'];
    foreach (self::SOURCE_META as $src_key => $src_meta) {
      $source_options[$src_key] = $src_meta['label'];
    }

    $client_groups = $vocab === 'client'
      ? $this->dictionaryManager->getDistinctValues('client', 'client_group')
      : [];
    $nom_types = $vocab === 'nomenclature'
      ? $this->dictionaryManager->getDistinctValues('nomenclature', 'nom_type')
      : [];

    $filter_args = [
      'company_id' => $company_id,
      'source_system' => $source,
      'status' => $status,
      'name_filter' => $name_filter,
      'client_group' => $client_group,
      'nom_type' => $nom_type,
      'search' => $search,
    ];

    $has_active_filters = $search !== ''
      || $company_id !== ''
      || $source !== ''
      || $status !== ''
      || $name_filter !== ''
      || $client_group !== ''
      || $nom_type !== '';

    $region_map = [];
    if ($vocab === 'client') {
      foreach ($this->dictionaryManager->findAll('region') as $reg) {
        $region_map[(int) $reg->id] = (string) $reg->name;
      }
    }

    $rows = [];
    $pager = NULL;
    $tree_max_depth = 0;
    $filtered_count = 0;
    $range_info = ['from' => 0, 'to' => 0, 'total' => 0];

    if ($is_tree) {
      $tree_result = $this->buildTreeRows(
        $vocab,
        $def,
        $filter_args,
        $has_active_filters,
        $companies,
        $region_map,
      );
      $rows = $tree_result['rows'];
      $tree_max_depth = $tree_result['max_depth'];
      $filtered_count = $tree_result['matched_count'];
      $range_info = [
        'from' => $rows !== [] ? 1 : 0,
        'to' => count($rows),
        'total' => $filtered_count,
      ];
    }
    else {
      $filtered_count = $this->dictionaryManager->countAll($vocab, $filter_args);
      $pager_obj = $this->pagerManager->createPager($filtered_count, $per_page);
      $page = $pager_obj->getCurrentPage();
      $offset = $page * $per_page;

      $items = $this->dictionaryManager->findAll($vocab, $filter_args + [
        'limit' => $per_page,
        'offset' => $offset,
        'sort' => $sort,
        'dir' => $dir,
      ]);

      $parent_map = [];
      if ($def['has_parent']) {
        foreach ($this->dictionaryManager->findAll($vocab) as $all_item) {
          $parent_map[(int) $all_item->id] = (string) $all_item->name;
        }
      }

      foreach ($items as $item) {
        $pid = (int) ($item->parent_id ?? 0);
        $parent_name = $pid > 0 && isset($parent_map[$pid]) ? $parent_map[$pid] : '';
        $rows[] = $this->formatRow($vocab, $def, $item, $companies, $region_map, [
          'parent_name' => $parent_name,
        ]);
      }

      $shown_count = count($rows);
      $range_info = [
        'from' => $shown_count > 0 ? $offset + 1 : 0,
        'to' => $offset + $shown_count,
        'total' => $filtered_count,
      ];

      if ($filtered_count > $per_page) {
        $pager = ['#type' => 'pager'];
      }
    }

    $base_url = Url::fromRoute('puls_core.dictionary_list', ['vocab' => $vocab])->toString();
    $persisted_query = array_filter([
      'q' => $search,
      'company_id' => $company_id,
      'source' => $source,
      'status' => $status,
      'name_filter' => $name_filter,
      'client_group' => $client_group,
      'nom_type' => $nom_type,
      'per_page' => !$is_tree && $per_page !== 50 ? (string) $per_page : '',
    ], static fn(string $v): bool => $v !== '');

    $columns = $this->buildColumns($vocab, $def, $is_tree, $persisted_query, $sort, $dir);

    $add_url = '';
    if (!$def['has_source'] || $vocab === 'direction') {
      $add_url = Url::fromRoute('puls_core.dictionary_add', ['vocab' => $vocab])->toString();
    }

    $tree_url = '';
    $flat_url = '';
    if ($def['has_parent']) {
      $tree_url = Url::fromRoute('puls_core.dictionary_list', ['vocab' => $vocab], [
        'query' => $persisted_query + ['view' => 'tree'],
      ])->toString();
      $flat_url = Url::fromRoute('puls_core.dictionary_list', ['vocab' => $vocab], [
        'query' => $persisted_query + ['view' => 'flat'],
      ])->toString();
    }

    $reset_url = Url::fromRoute('puls_core.dictionary_list', ['vocab' => $vocab], [
      'query' => $def['has_parent'] ? ['view' => $view_mode] : [],
    ])->toString();

    return [
      '#theme' => 'puls_dictionary_admin',
      '#vocab' => $vocab,
      '#def' => $def + ['description' => self::VOCAB_DESCRIPTIONS[$vocab] ?? ''],
      '#tabs' => $tabs,
      '#stats' => $vocab_stats + ['filtered' => $filtered_count],
      '#filters' => [
        'q' => $search,
        'company_id' => $company_id,
        'source' => $source,
        'status' => $status,
        'name_filter' => $name_filter,
        'client_group' => $client_group,
        'nom_type' => $nom_type,
        'per_page' => $per_page,
      ],
      '#options' => [
        'companies' => $company_options,
        'sources' => $source_options,
        'statuses' => [
          '' => 'Все статусы',
          'active' => 'Только активные',
          'inactive' => 'Отключённые',
        ],
        'name_filters' => [
          '' => 'Все названия',
          'filled' => 'С названием',
          'empty' => 'Без названия (пустые)',
        ],
        'client_groups' => $client_groups,
        'nom_types' => $nom_types,
        'per_page' => [25, 50, 100, 200],
      ],
      '#has_active_filters' => $has_active_filters,
      '#view_mode' => $view_mode,
      '#is_tree' => $is_tree,
      '#tree_max_depth' => $tree_max_depth,
      '#columns' => $columns,
      '#rows' => $rows,
      '#pager' => $pager,
      '#range_info' => $range_info,
      '#add_url' => $add_url,
      '#reset_url' => $reset_url,
      '#tree_url' => $tree_url,
      '#flat_url' => $flat_url,
      '#base_url' => $base_url,
      '#sort' => $sort,
      '#dir' => $dir,
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Строит плоский упорядоченный DFS-список строк для древовидного отображения.
   *
   * @param array<string, mixed> $def
   * @param array<string, mixed> $filter_args
   * @param array<int, object> $companies
   * @param array<int, string> $region_map
   *
   * @return array{rows: array<int, array<string, mixed>>, max_depth: int, matched_count: int}
   */
  private function buildTreeRows(
    string $vocab,
    array $def,
    array $filter_args,
    bool $has_active_filters,
    array $companies,
    array $region_map,
  ): array {
    $all_items = $this->dictionaryManager->findAll($vocab);
    if ($all_items === []) {
      return ['rows' => [], 'max_depth' => 0, 'matched_count' => 0];
    }

    $matched_ids = [];
    $keep_ids = [];
    if ($has_active_filters) {
      $matched_items = $this->dictionaryManager->findAll($vocab, $filter_args);
      foreach ($matched_items as $mid => $m_row) {
        $matched_ids[(int) $mid] = TRUE;
        $keep_ids[(int) $mid] = TRUE;

        // Подтягиваем всех предков вверх по parent_id, чтобы сохранить ветку дерева.
        $curr_parent = (int) ($m_row->parent_id ?? 0);
        $visited = [(int) $mid => TRUE];
        while ($curr_parent > 0 && isset($all_items[$curr_parent]) && !isset($visited[$curr_parent])) {
          $keep_ids[$curr_parent] = TRUE;
          $visited[$curr_parent] = TRUE;
          $curr_parent = (int) ($all_items[$curr_parent]->parent_id ?? 0);
        }
      }
      if ($keep_ids === []) {
        return ['rows' => [], 'max_depth' => 0, 'matched_count' => 0];
      }
    }
    else {
      foreach ($all_items as $id => $item) {
        $matched_ids[(int) $id] = TRUE;
        $keep_ids[(int) $id] = TRUE;
      }
    }

    $by_parent = [];
    foreach ($all_items as $id => $item) {
      $nid = (int) $id;
      if (!isset($keep_ids[$nid])) {
        continue;
      }
      $pid = (int) ($item->parent_id ?? 0);
      if ($pid > 0 && !isset($all_items[$pid])) {
        // Сироту без существующего родителя выводим в корне дерева.
        $pid = 0;
      }
      $by_parent[$pid][] = $item;
    }

    $rows = [];
    $max_depth = 0;
    $visited_dfs = [];

    $walk = function (int $parent_id, int $depth, array $ancestors) use (
      &$walk,
      &$rows,
      &$max_depth,
      &$visited_dfs,
      $by_parent,
      $all_items,
      $matched_ids,
      $has_active_filters,
      $vocab,
      $def,
      $companies,
      $region_map,
    ): void {
      foreach ($by_parent[$parent_id] ?? [] as $node) {
        $nid = (int) $node->id;
        if (isset($visited_dfs[$nid])) {
          continue;
        }
        $visited_dfs[$nid] = TRUE;

        if ($depth > $max_depth) {
          $max_depth = $depth;
        }

        $children = $by_parent[$nid] ?? [];
        $has_children = $children !== [];
        $children_count = count($children);

        $node_name = trim((string) $node->name);
        $display_name = $node_name !== '' ? $node_name : '(без названия)';
        $path_parts = array_merge($ancestors, [$display_name]);
        $path = implode(' → ', $path_parts);

        $pid = (int) ($node->parent_id ?? 0);
        $parent_row_id = ($pid > 0 && isset($all_items[$pid])) ? 'node-' . $pid : '';
        $parent_name = ($pid > 0 && isset($all_items[$pid])) ? trim((string) $all_items[$pid]->name) : '';

        $search_parts = [
          $node_name,
          $path,
          (string) $nid,
          (string) ($node->code ?? ''),
          (string) ($node->external_id ?? ''),
        ];
        $search_text = mb_strtolower(implode(' ', array_filter($search_parts, static fn(string $s): bool => $s !== '')));

        $rows[] = $this->formatRow($vocab, $def, $node, $companies, $region_map, [
          'depth' => $depth,
          'has_children' => $has_children,
          'children_count' => $children_count,
          'parent_name' => $parent_name,
          'path' => $path,
          'row_id' => 'node-' . $nid,
          'parent_row_id' => $parent_row_id,
          'is_expanded' => $has_active_filters || $depth === 0,
          'is_ancestor_only' => $has_active_filters && !isset($matched_ids[$nid]),
          'search_text' => $search_text,
        ]);

        if ($has_children) {
          $walk($nid, $depth + 1, $path_parts);
        }
      }
    };

    $walk(0, 0, []);

    return [
      'rows' => $rows,
      'max_depth' => $max_depth,
      'matched_count' => count($matched_ids),
    ];
  }

  /**
   * Формирует нормализованные данные строки таблицы для Twig-шаблона.
   *
   * @param array<string, mixed> $def
   * @param array<int, object> $companies
   * @param array<int, string> $region_map
   * @param array<string, mixed> $tree_meta
   *
   * @return array<string, mixed>
   */
  private function formatRow(
    string $vocab,
    array $def,
    object $item,
    array $companies,
    array $region_map,
    array $tree_meta = [],
  ): array {
    $id = (int) $item->id;
    $raw_name = (string) ($item->name ?? '');
    $trimmed_name = trim($raw_name);
    $is_empty_name = $trimmed_name === '';

    $company_label = '';
    if ($def['has_company']) {
      $cid = (int) ($item->company_id ?? 0);
      $company_label = ($cid > 0 && isset($companies[$cid]))
        ? (string) $companies[$cid]->short_name
        : 'Общий / не указана';
    }

    $source = $def['has_source'] ? (string) ($item->source_system ?? '') : '';
    $source_info = self::SOURCE_META[$source] ?? ['label' => $source !== '' ? $source : '—', 'variant' => 'neutral'];

    $external_id = $def['has_external_id'] ? trim((string) ($item->external_id ?? '')) : '';
    $external_id_short = $external_id;
    if (mb_strlen($external_id) > 18) {
      $external_id_short = mb_substr($external_id, 0, 8) . '…' . mb_substr($external_id, -4);
    }

    $is_active = !$def['has_active'] || !empty($item->is_active);
    $can_edit = !$def['has_source'] || $source === 'manual';
    $edit_url = $can_edit
      ? Url::fromRoute('puls_core.dictionary_edit', ['vocab' => $vocab, 'id' => $id])->toString()
      : '';

    $region_name = '';
    if ($vocab === 'client') {
      $rid = (int) ($item->region_id ?? 0);
      if ($rid > 0 && isset($region_map[$rid])) {
        $region_name = trim($region_map[$rid]) !== '' ? $region_map[$rid] : '#' . $rid;
      }
    }

    return [
      'id' => $id,
      'name' => $trimmed_name,
      'is_empty_name' => $is_empty_name,
      'company' => $company_label,
      'source' => $source,
      'source_label' => $source_info['label'],
      'source_variant' => $source_info['variant'],
      'external_id' => $external_id,
      'external_id_short' => $external_id_short,
      'is_active' => $is_active,
      'status_label' => $is_active ? 'Активен' : 'Отключён',
      'status_variant' => $is_active ? 'success' : 'neutral',
      'can_edit' => $can_edit,
      'edit_url' => $edit_url,
      // Профильные поля отдельных справочников
      'artikul' => $vocab === 'nomenclature' ? (string) ($item->artikul ?? '') : '',
      'unit' => $vocab === 'nomenclature' ? (string) ($item->unit ?? '') : '',
      'nom_type' => $vocab === 'nomenclature' ? (string) ($item->nom_type ?? '') : '',
      'is_excluded' => $vocab === 'nomenclature' && !empty($item->is_excluded),
      'inn' => $vocab === 'client' ? (string) ($item->inn ?? '') : '',
      'client_group' => $vocab === 'client' ? (string) ($item->client_group ?? '') : '',
      'region_name' => $region_name,
      'iso_code' => $vocab === 'currency' ? (string) ($item->iso_code ?? '') : '',
      'code' => in_array($vocab, ['bdr_item', 'bdds_item'], TRUE) ? (string) ($item->code ?? '') : '',
      'sort_order' => in_array($vocab, ['direction', 'bdr_item', 'bdds_item'], TRUE) ? (int) ($item->sort_order ?? 0) : NULL,
      // Поля иерархии
      'depth' => (int) ($tree_meta['depth'] ?? 0),
      'has_children' => (bool) ($tree_meta['has_children'] ?? FALSE),
      'children_count' => (int) ($tree_meta['children_count'] ?? 0),
      'parent_name' => (string) ($tree_meta['parent_name'] ?? ''),
      'path' => (string) ($tree_meta['path'] ?? ''),
      'row_id' => (string) ($tree_meta['row_id'] ?? ''),
      'parent_row_id' => (string) ($tree_meta['parent_row_id'] ?? ''),
      'is_expanded' => (bool) ($tree_meta['is_expanded'] ?? FALSE),
      'is_ancestor_only' => (bool) ($tree_meta['is_ancestor_only'] ?? FALSE),
      'search_text' => (string) ($tree_meta['search_text'] ?? ''),
    ];
  }

  /**
   * Формирует список колонок таблицы с поддержкой серверной сортировки в плоском режиме.
   *
   * @param array<string, mixed> $def
   * @param array<string, string> $persisted_query
   *
   * @return array<int, array<string, mixed>>
   */
  private function buildColumns(
    string $vocab,
    array $def,
    bool $is_tree,
    array $persisted_query,
    string $active_sort,
    string $active_dir,
  ): array {
    $raw_columns = [
      ['key' => 'name', 'label' => 'Название', 'sort_field' => 'name', 'is_num' => FALSE],
    ];

    if ($vocab === 'currency') {
      $raw_columns[] = ['key' => 'iso_code', 'label' => 'Код ISO', 'sort_field' => 'iso_code', 'is_num' => FALSE];
    }
    if ($vocab === 'nomenclature') {
      $raw_columns[] = ['key' => 'artikul', 'label' => 'Артикул', 'sort_field' => 'artikul', 'is_num' => FALSE];
      $raw_columns[] = ['key' => 'nom_type', 'label' => 'Вид', 'sort_field' => 'nom_type', 'is_num' => FALSE];
      $raw_columns[] = ['key' => 'unit', 'label' => 'Ед.', 'sort_field' => '', 'is_num' => FALSE];
    }
    if ($vocab === 'client') {
      $raw_columns[] = ['key' => 'inn', 'label' => 'ИНН', 'sort_field' => 'inn', 'is_num' => FALSE];
      $raw_columns[] = ['key' => 'client_group', 'label' => 'Группа', 'sort_field' => 'client_group', 'is_num' => FALSE];
      $raw_columns[] = ['key' => 'region_name', 'label' => 'Регион', 'sort_field' => '', 'is_num' => FALSE];
    }
    if (in_array($vocab, ['bdr_item', 'bdds_item'], TRUE)) {
      $raw_columns[] = ['key' => 'code', 'label' => 'Код', 'sort_field' => 'code', 'is_num' => FALSE];
    }
    if (in_array($vocab, ['direction', 'bdr_item', 'bdds_item'], TRUE)) {
      $raw_columns[] = ['key' => 'sort_order', 'label' => 'Порядок', 'sort_field' => 'sort_order', 'is_num' => TRUE];
    }
    if ($def['has_company']) {
      $raw_columns[] = ['key' => 'company', 'label' => 'Предприятие', 'sort_field' => 'company_id', 'is_num' => FALSE];
    }
    if ($def['has_source']) {
      $raw_columns[] = ['key' => 'source', 'label' => 'Источник', 'sort_field' => 'source_system', 'is_num' => FALSE];
    }
    if ($def['has_external_id']) {
      $raw_columns[] = ['key' => 'external_id', 'label' => 'Внешний ID (1С)', 'sort_field' => '', 'is_num' => FALSE];
    }
    if ($def['has_active']) {
      $raw_columns[] = ['key' => 'status', 'label' => 'Статус', 'sort_field' => 'is_active', 'is_num' => FALSE];
    }
    $raw_columns[] = ['key' => 'id', 'label' => 'ID', 'sort_field' => 'id', 'is_num' => TRUE];
    $raw_columns[] = ['key' => 'actions', 'label' => 'Действия', 'sort_field' => '', 'is_num' => FALSE];

    $columns = [];
    foreach ($raw_columns as $col) {
      $sort_field = $col['sort_field'];
      $sort_url = '';
      $sort_dir = '';

      if (!$is_tree && $sort_field !== '') {
        $is_current = $active_sort === $sort_field;
        $next_dir = ($is_current && $active_dir === 'asc') ? 'desc' : 'asc';
        $sort_dir = $is_current ? $active_dir : '';
        $sort_url = Url::fromRoute('puls_core.dictionary_list', ['vocab' => $vocab], [
          'query' => $persisted_query + [
            'view' => 'flat',
            'sort' => $sort_field,
            'dir' => $next_dir,
          ],
        ])->toString();
      }

      $columns[] = [
        'key' => $col['key'],
        'label' => $col['label'],
        'is_num' => $col['is_num'],
        'sortable' => !$is_tree && $sort_field !== '',
        'sort_url' => $sort_url,
        'sort_dir' => $sort_dir,
      ];
    }

    return $columns;
  }

}
