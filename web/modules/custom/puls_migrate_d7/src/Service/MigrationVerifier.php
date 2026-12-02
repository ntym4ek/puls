<?php

declare(strict_types=1);

namespace Drupal\puls_migrate_d7\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Password\PasswordInterface;
use Drupal\puls_storage\Repository\CompanyRepository;

//<editor-fold defaultstate="collapsed" desc="Описание: автоматическая математическая и структурная сверка D7 vs Puls">
// Назначение: сравнивает количество записей, контрольные суммы (в т.ч. в разрезе годов 2020-2026),
// фильтрацию отключённых пользователей, совместимость паролей через core/phpass и привязку
// Joy Premium (jp) к СТРАДЕ без допуска к Торговому Дому.
//</editor-fold>

/**
 * Сервис автоматической сверки результатов миграции между Drupal 7 и Puls.
 */
final class MigrationVerifier {

  private const EPSILON = 0.01;

  public function __construct(
    private readonly Connection $database,
    private readonly PasswordInterface $passwordHasher,
    private readonly CompanyRepository $companyRepository,
  ) {}

  /**
   * Выполняет полный набор проверок D7 vs Puls.
   *
   * @return array{all_passed: bool, passed_count: int, failed_count: int, checks: array<int, array<string, mixed>>}
   */
  public function verify(Connection $legacy): array {
    $checks = [];
    $add = static function (array &$list, string $category, string $label, string|int|float $d7, string|int|float $d11, string|int|float $diff, bool $passed): void {
      $list[] = [
        'category' => $category,
        'check' => $label,
        'd7_value' => (string) $d7,
        'd11_value' => (string) $d11,
        'diff' => (string) $diff,
        'passed' => $passed,
      ];
    };

    $this->verifyUsersAndPasswords($legacy, $checks, $add);
    $this->verifyDictionaries($legacy, $checks, $add);
    $this->verifyFacts($legacy, $checks, $add);
    $this->verifyRegistries($legacy, $checks, $add);

    $passedCount = 0;
    $failedCount = 0;
    foreach ($checks as $row) {
      if ($row['passed']) {
        $passedCount++;
      }
      else {
        $failedCount++;
      }
    }

    return [
      'all_passed' => ($failedCount === 0),
      'passed_count' => $passedCount,
      'failed_count' => $failedCount,
      'checks' => $checks,
    ];
  }

  /**
   * Проверяет активных пользователей, исключение заблокированных, пароли и доступ jp.
   *
   * @param array<int, array<string, mixed>> $checks
   */
  private function verifyUsersAndPasswords(Connection $legacy, array &$checks, callable $add): void {
    $d7Active = $legacy->query(
      'SELECT uid, name, mail, pass FROM {users} WHERE uid > 1 AND status = 1 ORDER BY uid ASC'
    )->fetchAll();
    $d7Blocked = $legacy->query(
      'SELECT uid, name, mail FROM {users} WHERE uid > 1 AND status = 0'
    )->fetchAll();

    $d11ActiveUsers = $this->database->query(
      'SELECT uid, name, mail, pass, status FROM {users_field_data} WHERE uid > 1 AND default_langcode = 1'
    )->fetchAllAssoc('uid');

    $activeByName = [];
    $activeByMail = [];
    foreach ($d11ActiveUsers as $u) {
      if ((int) $u->status === 1) {
        $activeByName[strtolower(trim((string) $u->name))] = $u;
        if (trim((string) $u->mail) !== '') {
          $activeByMail[strtolower(trim((string) $u->mail))] = $u;
        }
      }
    }

    $matchedActive = 0;
    $validPassHashes = 0;
    foreach ($d7Active as $row) {
      $mailKey = strtolower(trim((string) $row->mail));
      $nameKey = strtolower(trim((string) $row->name));
      $u11 = ($mailKey !== '' && isset($activeByMail[$mailKey])) ? $activeByMail[$mailKey] : ($activeByName[$nameKey] ?? NULL);
      if ($u11 !== NULL) {
        $matchedActive++;
        $p = (string) $u11->pass;
        if (str_starts_with($p, '$S$') || str_starts_with($p, '$2y$')) {
          $validPassHashes++;
        }
      }
    }

    $add(
      $checks,
      'Пользователи',
      'Активные пользователи D7 (status=1, uid>1)',
      count($d7Active),
      $matchedActive,
      count($d7Active) - $matchedActive,
      count($d7Active) === $matchedActive
    );

    $blockedLeaks = 0;
    foreach ($d7Blocked as $row) {
      $mailKey = strtolower(trim((string) $row->mail));
      $nameKey = strtolower(trim((string) $row->name));
      if (($mailKey !== '' && isset($activeByMail[$mailKey])) || isset($activeByName[$nameKey])) {
        $blockedLeaks++;
      }
    }
    $add(
      $checks,
      'Пользователи',
      'Отключённые D7 (status=0) отсутствуют среди активных в Puls',
      count($d7Blocked) . ' искл.',
      $blockedLeaks . ' утечек',
      $blockedLeaks,
      $blockedLeaks === 0
    );

    $add(
      $checks,
      'Пользователи',
      'Сохранённые хеши паролей ($S$ / $2y$)',
      count($d7Active),
      $validPassHashes,
      count($d7Active) - $validPassHashes,
      count($d7Active) === $validPassHashes
    );

    // Проверка работы сервиса phpass на эталонном $S$-хеше D7.
    $probeHash = '$S$D12345678GnO9d7GFmQ75g01JkwmqTvry5KLSMzcBKgKofC5OZhF';
    $phpassOk = $this->passwordHasher->check('SecretPass123!', $probeHash)
      && !$this->passwordHasher->check('wrong-pass', $probeHash)
      && $this->passwordHasher->needsRehash($probeHash);
    $add(
      $checks,
      'Пользователи',
      'Совместимость сервиса password (phpass) с D7 $S$-хешем',
      'check+rehash=TRUE',
      $phpassOk ? 'OK' : 'FAIL',
      $phpassOk ? '0' : '1',
      $phpassOk
    );

    // Проверка прав на Joy Premium (jp): открыт у strada user, закрыт у чистого trade_house user.
    $this->companyRepository->resetCache();
    $stId = (int) ($this->companyRepository->getByCode('st')?->id ?? 0);
    $jpId = (int) ($this->companyRepository->getByCode('jp')?->id ?? 0);
    $tdId = (int) ($this->companyRepository->getByCode('td')?->id ?? 0);

    $userCompanies = [];
    foreach ($this->database->query('SELECT uid, company_id FROM {puls_user_company}')->fetchAll() as $uc) {
      $userCompanies[(int) $uc->uid][] = (int) $uc->company_id;
    }

    $d7RoleRows = $legacy->query(
      'SELECT u.uid, u.name, u.mail, GROUP_CONCAT(r.rid) AS rids
       FROM {users} u
       JOIN {users_roles} ur ON ur.uid = u.uid
       JOIN {role} r ON r.rid = ur.rid
       WHERE u.uid > 1 AND u.status = 1
       GROUP BY u.uid, u.name, u.mail'
    )->fetchAll();

    $stradaMismatches = 0;
    $tdJpLeaks = 0;
    foreach ($d7RoleRows as $rr) {
      $rids = array_map('intval', explode(',', (string) $rr->rids));
      if (in_array(3, $rids, TRUE)) {
        continue;
      }
      $mailKey = strtolower(trim((string) $rr->mail));
      $nameKey = strtolower(trim((string) $rr->name));
      $u11 = ($mailKey !== '' && isset($activeByMail[$mailKey])) ? $activeByMail[$mailKey] : ($activeByName[$nameKey] ?? NULL);
      if ($u11 === NULL) {
        continue;
      }
      $allowed = $userCompanies[(int) $u11->uid] ?? [];
      if (in_array(12, $rids, TRUE)) {
        if (!in_array($stId, $allowed, TRUE) || !in_array($jpId, $allowed, TRUE)) {
          $stradaMismatches++;
        }
      }
      elseif (in_array(4, $rids, TRUE)) {
        if (!in_array($tdId, $allowed, TRUE) || in_array($jpId, $allowed, TRUE)) {
          $tdJpLeaks++;
        }
      }
    }

    $add(
      $checks,
      'Доступ',
      'strada user -> открыты st и jp (без trade_house -> jp)',
      '0 ошибок',
      sprintf('st/jp=%d, td->jp=%d', $stradaMismatches, $tdJpLeaks),
      $stradaMismatches + $tdJpLeaks,
      ($stradaMismatches + $tdJpLeaks) === 0
    );
  }

  /**
   * Проверяет полноту справочников и сохранение 12 контекстов компаний + 10 исключений ТД.
   *
   * @param array<int, array<string, mixed>> $checks
   */
  private function verifyDictionaries(Connection $legacy, array &$checks, callable $add): void {
    $vids = $legacy->query('SELECT machine_name, vid FROM {taxonomy_vocabulary}')->fetchAllKeyed();

    $companyCnt = (int) $this->database->query('SELECT COUNT(*) FROM {puls_company}')->fetchField();
    $add($checks, 'Справочники', 'puls_company (11 юрлиц + Joy Premium)', 12, $companyCnt, 12 - $companyCnt, $companyCnt === 12);

    $simpleChecks = [
      'puls_region' => ['vocs' => ['regions'], 'label' => 'Регионы (puls_region)'],
      'puls_warehouse' => ['vocs' => ['warehouses'], 'label' => 'Склады (puls_warehouse)'],
      'puls_culture' => ['vocs' => ['cultures'], 'label' => 'Культуры (puls_culture)'],
      'puls_outcome_category' => ['vocs' => ['outcome_categories'], 'label' => 'Статьи расходов (puls_outcome_category)'],
      'puls_bdr_item' => ['vocs' => ['bdr'], 'label' => 'Статьи БДР (puls_bdr_item)'],
      'puls_bdds_item' => ['vocs' => ['bdds'], 'label' => 'Статьи БДДС (puls_bdds_item)'],
      'puls_direction' => ['vocs' => ['directions'], 'label' => 'Направления (puls_direction)'],
    ];

    foreach ($simpleChecks as $table => $info) {
      $vocIds = [];
      foreach ($info['vocs'] as $mn) {
        if (isset($vids[$mn])) {
          $vocIds[] = (int) $vids[$mn];
        }
      }
      $d7Cnt = $vocIds === [] ? 0 : (int) $legacy->query(
        'SELECT COUNT(*) FROM {taxonomy_term_data} WHERE vid IN (:vids[])',
        [':vids[]' => $vocIds]
      )->fetchField();
      $d11Cnt = (int) $this->database->query('SELECT COUNT(*) FROM {' . $table . '}')->fetchField();
      $add($checks, 'Справочники', $info['label'], $d7Cnt, $d11Cnt, $d7Cnt - $d11Cnt, $d7Cnt === $d11Cnt);
    }

    $clientsCnt = isset($vids['clients'])
      ? (int) $legacy->query('SELECT COUNT(*) FROM {taxonomy_term_data} WHERE vid = :vid', [':vid' => $vids['clients']])->fetchField()
      : 0;
    $d11ClientsCnt = (int) $this->database->query('SELECT COUNT(*) FROM {puls_client}')->fetchField();
    $add(
      $checks,
      'Справочники',
      'Контрагенты (clients + уникальные clients_td)',
      '>= ' . $clientsCnt,
      $d11ClientsCnt,
      $d11ClientsCnt - $clientsCnt,
      $d11ClientsCnt >= $clientsCnt
    );

    $nomCnt = isset($vids['nomenklatura'])
      ? (int) $legacy->query('SELECT COUNT(*) FROM {taxonomy_term_data} WHERE vid = :vid', [':vid' => $vids['nomenklatura']])->fetchField()
      : 0;
    $d11NomCnt = (int) $this->database->query('SELECT COUNT(*) FROM {puls_nomenclature}')->fetchField();
    $add(
      $checks,
      'Справочники',
      'Номенклатура (nomenklatura + уникальные nomenklatura_td)',
      '>= ' . $nomCnt,
      $d11NomCnt,
      $d11NomCnt - $nomCnt,
      $d11NomCnt >= $nomCnt
    );

    $excludedCnt = (int) $this->database->query('SELECT COUNT(*) FROM {puls_nomenclature} WHERE is_excluded = 1')->fetchField();
    $add($checks, 'Справочники', 'Исключённая номенклатура ТД (is_excluded=1)', 10, $excludedCnt, 10 - $excludedCnt, $excludedCnt === 10);
  }

  /**
   * Проверяет количество и суммы витрин фактов (в т.ч. в разрезе годов).
   *
   * @param array<int, array<string, mixed>> $checks
   */
  private function verifyFacts(Connection $legacy, array &$checks, callable $add): void {
    // 1. eck_ship -> puls_trade_production (domain='ship').
    $d7Ship = $legacy->query(
      'SELECT COUNT(*) AS cnt,
              ROUND(SUM(COALESCE(fa.field_s_amount_value, 0)), 2) AS sum_amount,
              ROUND(SUM(COALESCE(fq.field_s_quantity_value, 0)), 4) AS sum_qty,
              ROUND(SUM(COALESCE(fnc.field_s_net_cost_value, 0)), 2) AS sum_net
       FROM {eck_ship} s
       LEFT JOIN {field_data_field_s_amount} fa ON fa.entity_id = s.id AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0
       LEFT JOIN {field_data_field_s_quantity} fq ON fq.entity_id = s.id AND fq.entity_type = :et AND fq.deleted = 0 AND fq.delta = 0
       LEFT JOIN {field_data_field_s_net_cost} fnc ON fnc.entity_id = s.id AND fnc.entity_type = :et AND fnc.deleted = 0 AND fnc.delta = 0',
      [':et' => 'ship']
    )->fetchObject();
    $d11Ship = $this->database->query(
      "SELECT COUNT(*) AS cnt,
              ROUND(SUM(amount), 2) AS sum_amount,
              ROUND(SUM(quantity), 4) AS sum_qty,
              ROUND(SUM(net_cost), 2) AS sum_net
       FROM {puls_trade_production} WHERE domain = 'ship'"
    )->fetchObject();

    $this->compareCountAndSums($checks, $add, 'Витрины', 'Отгрузки (eck_ship -> ship)', $d7Ship, $d11Ship, [
      'sum_amount' => ['label' => 'сумма', 'decimals' => 2],
      'sum_qty' => ['label' => 'количество', 'decimals' => 4],
      'sum_net' => ['label' => 'себестоимость', 'decimals' => 2],
    ]);

    $this->verifyYearlySums(
      $legacy,
      $checks,
      $add,
      'Витрины (годы)',
      'Отгрузки (amount)',
      "SELECT YEAR(DATE_ADD('1970-01-01 00:00:00', INTERVAL fdt.field_s_date_value SECOND)) AS y,
              ROUND(SUM(COALESCE(fa.field_s_amount_value, 0)), 2) AS s
       FROM {eck_ship} e
       JOIN {field_data_field_s_date} fdt ON fdt.entity_id = e.id AND fdt.entity_type = 'ship' AND fdt.deleted = 0 AND fdt.delta = 0
       LEFT JOIN {field_data_field_s_amount} fa ON fa.entity_id = e.id AND fa.entity_type = 'ship' AND fa.deleted = 0 AND fa.delta = 0
       WHERE fdt.field_s_date_value > 0
       GROUP BY y",
      "SELECT CAST(SUBSTRING(record_date, 1, 4) AS UNSIGNED) AS y, ROUND(SUM(amount), 2) AS s
       FROM {puls_trade_production}
       WHERE domain = 'ship' AND record_date <> ''
       GROUP BY y"
    );

    // 2. eck_plan -> puls_trade_production (domain='prod_plan').
    if ($legacy->schema()->tableExists('eck_plan')) {
      $d7Plan = $legacy->query(
        'SELECT COUNT(*) AS cnt, ROUND(SUM(COALESCE(fo.field_output_value, 0)), 4) AS sum_qty
         FROM {eck_plan} p
         LEFT JOIN {field_data_field_output} fo ON fo.entity_id = p.id AND fo.entity_type = :et AND fo.deleted = 0 AND fo.delta = 0',
        [':et' => 'plan']
      )->fetchObject();
      $d11Plan = $this->database->query(
        "SELECT COUNT(*) AS cnt, ROUND(SUM(quantity), 4) AS sum_qty FROM {puls_trade_production} WHERE domain = 'prod_plan'"
      )->fetchObject();
      $this->compareCountAndSums($checks, $add, 'Витрины', 'План/выпуск АХ (eck_plan -> prod_plan)', $d7Plan, $d11Plan, [
        'sum_qty' => ['label' => 'выпуск', 'decimals' => 4],
      ]);
    }

    // 3. eck_production (production/clients) -> puls_trade_production (domain IN prod, prod_client).
    if ($legacy->schema()->tableExists('eck_production')) {
      $d7Prod = $legacy->query(
        'SELECT COUNT(*) AS cnt, ROUND(SUM(COALESCE(fv.field_prod_volume_value, 0)), 4) AS sum_qty
         FROM {eck_production} pr
         LEFT JOIN {field_data_field_prod_volume} fv ON fv.entity_id = pr.id AND fv.entity_type = :et AND fv.deleted = 0 AND fv.delta = 0
         WHERE pr.type <> :dir_bundle',
        [':et' => 'production', ':dir_bundle' => 'directions']
      )->fetchObject();
      $d11Prod = $this->database->query(
        "SELECT COUNT(*) AS cnt, ROUND(SUM(quantity), 4) AS sum_qty FROM {puls_trade_production} WHERE domain IN ('prod', 'prod_client')"
      )->fetchObject();
      $this->compareCountAndSums($checks, $add, 'Витрины', 'Производство (eck_production)', $d7Prod, $d11Prod, [
        'sum_qty' => ['label' => 'объём', 'decimals' => 4],
      ]);

      // 3а. eck_production (type='directions') -> puls_kpi_metric ('production.by_directions').
      $d7ProdDir = $legacy->query(
        'SELECT COUNT(*) AS cnt, ROUND(SUM(COALESCE(fv.field_prod_volume_value, 0)), 4) AS sum_qty
         FROM {eck_production} pr
         LEFT JOIN {field_data_field_prod_volume} fv ON fv.entity_id = pr.id AND fv.entity_type = :et AND fv.deleted = 0 AND fv.delta = 0
         WHERE pr.type = :dir_bundle',
        [':et' => 'production', ':dir_bundle' => 'directions']
      )->fetchObject();
      $d11ProdDir = $this->database->query(
        "SELECT COUNT(*) AS cnt, ROUND(SUM(value_units), 4) AS sum_qty
         FROM {puls_kpi_metric} WHERE metric_code = 'production.by_directions'"
      )->fetchObject();
      $this->compareCountAndSums($checks, $add, 'Витрины', 'Производство по направлениям (production/directions)', $d7ProdDir, $d11ProdDir, [
        'sum_qty' => ['label' => 'объём', 'decimals' => 4],
      ]);
    }

    // 4. eck_cash_income -> puls_cash_flow (flow_dir='in').
    if ($legacy->schema()->tableExists('eck_cash_income')) {
      $d7In = $legacy->query(
        'SELECT COUNT(*) AS cnt, ROUND(SUM(COALESCE(fa.field_ci_amount_value, 0)), 2) AS sum_amount
         FROM {eck_cash_income} ci
         LEFT JOIN {field_data_field_ci_amount} fa ON fa.entity_id = ci.id AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0',
        [':et' => 'cash_income']
      )->fetchObject();
      $d11In = $this->database->query(
        "SELECT COUNT(*) AS cnt, ROUND(SUM(amount), 2) AS sum_amount FROM {puls_cash_flow} WHERE flow_dir = 'in'"
      )->fetchObject();
      $this->compareCountAndSums($checks, $add, 'Витрины', 'Приход ДС (eck_cash_income -> in)', $d7In, $d11In, [
        'sum_amount' => ['label' => 'сумма', 'decimals' => 2],
      ]);

      $this->verifyYearlySums(
        $legacy,
        $checks,
        $add,
        'Витрины (годы)',
        'Приход ДС (amount)',
        "SELECT YEAR(DATE_ADD('1970-01-01 00:00:00', INTERVAL fdt.field_ci_date_value SECOND)) AS y,
                ROUND(SUM(COALESCE(fa.field_ci_amount_value, 0)), 2) AS s
         FROM {eck_cash_income} e
         JOIN {field_data_field_ci_date} fdt ON fdt.entity_id = e.id AND fdt.entity_type = 'cash_income' AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_ci_amount} fa ON fa.entity_id = e.id AND fa.entity_type = 'cash_income' AND fa.deleted = 0 AND fa.delta = 0
         WHERE fdt.field_ci_date_value > 0
         GROUP BY y",
        "SELECT CAST(SUBSTRING(record_date, 1, 4) AS UNSIGNED) AS y, ROUND(SUM(amount), 2) AS s
         FROM {puls_cash_flow}
         WHERE flow_dir = 'in' AND record_date <> ''
         GROUP BY y"
      );
    }

    // 5. eck_cash_outcome -> puls_cash_flow (flow_dir='out').
    if ($legacy->schema()->tableExists('eck_cash_outcome')) {
      $d7Out = $legacy->query(
        'SELECT COUNT(*) AS cnt, ROUND(SUM(COALESCE(fa.field_co_amount_value, 0)), 2) AS sum_amount
         FROM {eck_cash_outcome} co
         LEFT JOIN {field_data_field_co_amount} fa ON fa.entity_id = co.id AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0',
        [':et' => 'cash_outcome']
      )->fetchObject();
      $d11Out = $this->database->query(
        "SELECT COUNT(*) AS cnt, ROUND(SUM(amount), 2) AS sum_amount FROM {puls_cash_flow} WHERE flow_dir = 'out'"
      )->fetchObject();
      $this->compareCountAndSums($checks, $add, 'Витрины', 'Расход ДС (eck_cash_outcome -> out)', $d7Out, $d11Out, [
        'sum_amount' => ['label' => 'сумма', 'decimals' => 2],
      ]);

      $this->verifyYearlySums(
        $legacy,
        $checks,
        $add,
        'Витрины (годы)',
        'Расход ДС (amount)',
        "SELECT YEAR(DATE_ADD('1970-01-01 00:00:00', INTERVAL fdt.field_co_date_value SECOND)) AS y,
                ROUND(SUM(COALESCE(fa.field_co_amount_value, 0)), 2) AS s
         FROM {eck_cash_outcome} e
         JOIN {field_data_field_co_date} fdt ON fdt.entity_id = e.id AND fdt.entity_type = 'cash_outcome' AND fdt.deleted = 0 AND fdt.delta = 0
         LEFT JOIN {field_data_field_co_amount} fa ON fa.entity_id = e.id AND fa.entity_type = 'cash_outcome' AND fa.deleted = 0 AND fa.delta = 0
         WHERE fdt.field_co_date_value > 0
         GROUP BY y",
        "SELECT CAST(SUBSTRING(record_date, 1, 4) AS UNSIGNED) AS y, ROUND(SUM(amount), 2) AS s
         FROM {puls_cash_flow}
         WHERE flow_dir = 'out' AND record_date <> ''
         GROUP BY y"
      );
    }

    // 6. eck_revenue -> puls_kpi_metric ('revenue.buh').
    if ($legacy->schema()->tableExists('eck_revenue')) {
      $d7Rev = $legacy->query(
        'SELECT COUNT(*) AS cnt, ROUND(SUM(COALESCE(fa.field_revenue_amount_value, 0)), 2) AS sum_amount
         FROM {eck_revenue} r
         LEFT JOIN {field_data_field_revenue_amount} fa ON fa.entity_id = r.id AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0',
        [':et' => 'revenue']
      )->fetchObject();
      $d11Rev = $this->database->query(
        "SELECT COUNT(*) AS cnt, ROUND(SUM(value_money), 2) AS sum_amount FROM {puls_kpi_metric} WHERE metric_code = 'revenue.buh'"
      )->fetchObject();
      $this->compareCountAndSums($checks, $add, 'Витрины', 'Выручка Бух (eck_revenue)', $d7Rev, $d11Rev, [
        'sum_amount' => ['label' => 'сумма', 'decimals' => 2],
      ]);
    }

    // 7. eck_debt -> puls_kpi_metric ('debt.%').
    $d7Debt = $legacy->query(
      'SELECT COUNT(*) AS cnt,
              ROUND(SUM(COALESCE(fa1.field_d_amount_value, 0)), 2) AS sum_a1,
              ROUND(SUM(COALESCE(fa2.field_d_amount2_value, 0)), 2) AS sum_a2
       FROM {eck_debt} d
       LEFT JOIN {field_data_field_d_amount} fa1 ON fa1.entity_id = d.id AND fa1.entity_type = :et AND fa1.deleted = 0 AND fa1.delta = 0
       LEFT JOIN {field_data_field_d_amount2} fa2 ON fa2.entity_id = d.id AND fa2.entity_type = :et AND fa2.deleted = 0 AND fa2.delta = 0',
      [':et' => 'debt']
    )->fetchObject();
    $d11Debt = $this->database->query(
      "SELECT COUNT(*) AS cnt,
              ROUND(SUM(value_money), 2) AS sum_a1,
              ROUND(SUM(value_money_extra), 2) AS sum_a2
       FROM {puls_kpi_metric} WHERE metric_code LIKE 'debt.%'"
    )->fetchObject();
    $this->compareCountAndSums($checks, $add, 'Витрины', 'Кредиты и задолженность (eck_debt)', $d7Debt, $d11Debt, [
      'sum_a1' => ['label' => 'сумма 1', 'decimals' => 2],
      'sum_a2' => ['label' => 'сумма 2', 'decimals' => 2],
    ]);

    // 8. eck_manual (без архивного production_by_directions) -> puls_kpi_metric ('manual.%').
    $d7Manual = $legacy->query(
      'SELECT COUNT(*) AS cnt,
              ROUND(SUM(COALESCE(fa.field_m_amount_value, 0)), 2) AS sum_a1,
              ROUND(SUM(COALESCE(fam.field_m_amount_month_value, 0)), 2) AS sum_a2,
              ROUND(SUM(COALESCE(fv.field_m_volume_value, 0)), 4) AS sum_vol
       FROM {eck_manual} m
       LEFT JOIN {field_data_field_m_amount} fa ON fa.entity_id = m.id AND fa.entity_type = :et AND fa.deleted = 0 AND fa.delta = 0
       LEFT JOIN {field_data_field_m_amount_month} fam ON fam.entity_id = m.id AND fam.entity_type = :et AND fam.deleted = 0 AND fam.delta = 0
       LEFT JOIN {field_data_field_m_volume} fv ON fv.entity_id = m.id AND fv.entity_type = :et AND fv.deleted = 0 AND fv.delta = 0
       WHERE m.type <> :skip_bundle',
      [':et' => 'manual', ':skip_bundle' => 'production_by_directions']
    )->fetchObject();
    $d11Manual = $this->database->query(
      "SELECT COUNT(*) AS cnt,
              ROUND(SUM(value_money), 2) AS sum_a1,
              ROUND(SUM(value_money_extra), 2) AS sum_a2,
              ROUND(SUM(value_units), 4) AS sum_vol
       FROM {puls_kpi_metric} WHERE metric_code LIKE 'manual.%'"
    )->fetchObject();
    $this->compareCountAndSums($checks, $add, 'Витрины', 'Ручной ввод и бюджеты (eck_manual)', $d7Manual, $d11Manual, [
      'sum_a1' => ['label' => 'сумма', 'decimals' => 2],
      'sum_a2' => ['label' => 'сумма/мес', 'decimals' => 2],
      'sum_vol' => ['label' => 'объём', 'decimals' => 4],
    ]);

    // 9. eck_remains (remains_brief) -> puls_kpi_metric ('inventory.remains_brief').
    if ($legacy->schema()->tableExists('eck_remains')) {
      $d7RemB = $legacy->query(
        "SELECT COUNT(*) AS cnt, ROUND(COALESCE(SUM(COALESCE(fa.field_rm_amount_value, 0)), 0), 2) AS sum_amount
         FROM {eck_remains} r
         LEFT JOIN {field_data_field_rm_amount} fa ON fa.entity_id = r.id AND fa.entity_type = 'remains' AND fa.deleted = 0 AND fa.delta = 0
         WHERE r.type = 'remains_brief'"
      )->fetchObject();
      $d11RemB = $this->database->query(
        "SELECT COUNT(*) AS cnt, ROUND(COALESCE(SUM(value_money), 0), 2) AS sum_amount
         FROM {puls_kpi_metric} WHERE metric_code = 'inventory.remains_brief'"
      )->fetchObject();
      $this->compareCountAndSums($checks, $add, 'Витрины', 'Краткие остатки (remains_brief)', $d7RemB, $d11RemB, [
        'sum_amount' => ['label' => 'сумма', 'decimals' => 2],
      ]);
    }
  }

  /**
   * Проверяет операционные реестры.
   *
   * @param array<int, array<string, mixed>> $checks
   */
  private function verifyRegistries(Connection $legacy, array &$checks, callable $add): void {
    // 1. Дебиторка по реализациям.
    if ($legacy->schema()->tableExists('eck_debt_realization')) {
      $d7Dr = $legacy->query(
        'SELECT COUNT(*) AS cnt,
                ROUND(COALESCE(SUM(COALESCE(fda.field_dr_doc_amount_value, 0)), 0), 2) AS sum_doc,
                ROUND(COALESCE(SUM(COALESCE(fdba.field_dr_debt_amount_value, 0)), 0), 2) AS sum_debt
         FROM {eck_debt_realization} dr
         LEFT JOIN {field_data_field_dr_doc_amount} fda ON fda.entity_id = dr.id AND fda.entity_type = :et AND fda.deleted = 0 AND fda.delta = 0
         LEFT JOIN {field_data_field_dr_debt_amount} fdba ON fdba.entity_id = dr.id AND fdba.entity_type = :et AND fdba.deleted = 0 AND fdba.delta = 0',
        [':et' => 'debt_realization']
      )->fetchObject();
      $d11Dr = $this->database->query(
        'SELECT COUNT(*) AS cnt,
                ROUND(COALESCE(SUM(doc_amount), 0), 2) AS sum_doc,
                ROUND(COALESCE(SUM(debt_amount), 0), 2) AS sum_debt
         FROM {puls_debt_realization}'
      )->fetchObject();
      $this->compareCountAndSums($checks, $add, 'Реестры', 'Дебиторка УПД (puls_debt_realization)', $d7Dr, $d11Dr, [
        'sum_doc' => ['label' => 'сумма док.', 'decimals' => 2],
        'sum_debt' => ['label' => 'долг', 'decimals' => 2],
      ]);
    }

    // 2. Банковские выписки.
    if ($legacy->schema()->tableExists('eck_bank_doc')) {
      $d7Bd = $legacy->query(
        'SELECT COUNT(*) AS cnt,
                ROUND(COALESCE(SUM(COALESCE(fin.field_bd_income_value, 0)), 0), 2) AS sum_in,
                ROUND(COALESCE(SUM(COALESCE(fout.field_bd_outcome_value, 0)), 0), 2) AS sum_out
         FROM {eck_bank_doc} bd
         LEFT JOIN {field_data_field_bd_income} fin ON fin.entity_id = bd.id AND fin.entity_type = :et AND fin.deleted = 0 AND fin.delta = 0
         LEFT JOIN {field_data_field_bd_outcome} fout ON fout.entity_id = bd.id AND fout.entity_type = :et AND fout.deleted = 0 AND fout.delta = 0',
        [':et' => 'bank_doc']
      )->fetchObject();
      $d11Bd = $this->database->query(
        'SELECT COUNT(*) AS cnt,
                ROUND(COALESCE(SUM(income), 0), 2) AS sum_in,
                ROUND(COALESCE(SUM(outcome), 0), 2) AS sum_out
         FROM {puls_bank_doc}'
      )->fetchObject();
      $this->compareCountAndSums($checks, $add, 'Реестры', 'Банк и касса (puls_bank_doc)', $d7Bd, $d11Bd, [
        'sum_in' => ['label' => 'приход', 'decimals' => 2],
        'sum_out' => ['label' => 'расход', 'decimals' => 2],
      ]);
    }

    // 3. Партионные остатки (сравниваем последний актуальный срез).
    if ($legacy->schema()->tableExists('eck_remains') && $legacy->schema()->tableExists('field_data_field_rm_date')) {
      $maxDateTs = (int) ($legacy->query(
        "SELECT MAX(fdt.field_rm_date_value)
         FROM {eck_remains} r
         INNER JOIN {field_data_field_rm_date} fdt ON fdt.entity_id = r.id AND fdt.entity_type = 'remains' AND fdt.deleted = 0 AND fdt.delta = 0
         WHERE r.type = 'remains'"
      )->fetchField() ?: 0);

      $d7Rem = $maxDateTs > 0
        ? $legacy->query(
          "SELECT COUNT(*) AS cnt, ROUND(COALESCE(SUM(COALESCE(fq.field_rm_quantity_value, 0)), 0), 4) AS sum_qty
           FROM {eck_remains} r
           INNER JOIN {field_data_field_rm_date} fdt ON fdt.entity_id = r.id AND fdt.entity_type = 'remains' AND fdt.deleted = 0 AND fdt.delta = 0 AND fdt.field_rm_date_value = :max_ts
           LEFT JOIN {field_data_field_rm_quantity} fq ON fq.entity_id = r.id AND fq.entity_type = 'remains' AND fq.deleted = 0 AND fq.delta = 0
           WHERE r.type = 'remains'",
          [':max_ts' => $maxDateTs]
        )->fetchObject()
        : (object) ['cnt' => 0, 'sum_qty' => 0];
      $d11Rem = $this->database->query(
        'SELECT COUNT(*) AS cnt, ROUND(COALESCE(SUM(quantity), 0), 4) AS sum_qty FROM {puls_remains}'
      )->fetchObject();
      $this->compareCountAndSums($checks, $add, 'Реестры', 'Складские остатки — последний срез (puls_remains)', $d7Rem, $d11Rem, [
        'sum_qty' => ['label' => 'количество', 'decimals' => 4],
      ]);
    }

    // 4. Цены КНР.
    if ($legacy->schema()->tableExists('eck_analog_price')) {
      $d7Ap = $legacy->query(
        'SELECT COUNT(*) AS cnt, ROUND(COALESCE(SUM(COALESCE(fp.field_ap_price_value, 0)), 0), 4) AS sum_price
         FROM {eck_analog_price} ap
         LEFT JOIN {field_data_field_ap_price} fp ON fp.entity_id = ap.id AND fp.entity_type = :et AND fp.deleted = 0 AND fp.delta = 0',
        [':et' => 'analog_price']
      )->fetchObject();
      $d11Ap = $this->database->query(
        'SELECT COUNT(*) AS cnt, ROUND(COALESCE(SUM(price), 0), 4) AS sum_price FROM {puls_analog_price}'
      )->fetchObject();
      $this->compareCountAndSums($checks, $add, 'Реестры', 'Цены производителей КНР (puls_analog_price)', $d7Ap, $d11Ap, [
        'sum_price' => ['label' => 'сумма цен', 'decimals' => 4],
      ]);
    }

    // 5. Курсы валют.
    if ($legacy->schema()->tableExists('eck_currency_rate')) {
      $d7Cr = $legacy->query(
        'SELECT COUNT(*) AS cnt, ROUND(COALESCE(SUM(COALESCE(fr.field_cr_rate_value, 0)), 0), 6) AS sum_rate
         FROM {eck_currency_rate} cr
         LEFT JOIN {field_data_field_cr_rate} fr ON fr.entity_id = cr.id AND fr.entity_type = :et AND fr.deleted = 0 AND fr.delta = 0',
        [':et' => 'currency_rate']
      )->fetchObject();
      $d11Cr = $this->database->query(
        'SELECT COUNT(*) AS cnt, ROUND(COALESCE(SUM(rate), 0), 6) AS sum_rate FROM {puls_currency_rate}'
      )->fetchObject();
      $this->compareCountAndSums($checks, $add, 'Реестры', 'Курсы валют (puls_currency_rate)', $d7Cr, $d11Cr, [
        'sum_rate' => ['label' => 'сумма курсов', 'decimals' => 6],
      ]);
    }

    // 6. Регистрации СЗР.
    if ($legacy->schema()->tableExists('eck_registration')) {
      $d7RegCnt = (int) $legacy->query('SELECT COUNT(*) FROM {eck_registration}')->fetchField();
      $d11RegCnt = (int) $this->database->query('SELECT COUNT(*) FROM {puls_registration}')->fetchField();
      $add($checks, 'Реестры', 'Регистрации СЗР (puls_registration)', $d7RegCnt, $d11RegCnt, $d7RegCnt - $d11RegCnt, $d7RegCnt === $d11RegCnt);
    }
  }

  /**
   * Сравнивает количество записей и набор числовых сумм.
   *
   * @param array<int, array<string, mixed>> $checks
   * @param array<string, array{label: string, decimals: int}> $sumFields
   */
  private function compareCountAndSums(
    array &$checks,
    callable $add,
    string $category,
    string $prefix,
    object $d7Row,
    object $d11Row,
    array $sumFields,
  ): void {
    $d7Cnt = (int) ($d7Row->cnt ?? 0);
    $d11Cnt = (int) ($d11Row->cnt ?? 0);
    $add($checks, $category, $prefix . ' — строки', $d7Cnt, $d11Cnt, $d7Cnt - $d11Cnt, $d7Cnt === $d11Cnt);

    foreach ($sumFields as $prop => $meta) {
      $v7 = (float) ($d7Row->{$prop} ?? 0);
      $v11 = (float) ($d11Row->{$prop} ?? 0);
      $diff = $v7 - $v11;
      $decimals = $meta['decimals'];
      $add(
        $checks,
        $category,
        $prefix . ' — ' . $meta['label'],
        number_format($v7, $decimals, '.', ' '),
        number_format($v11, $decimals, '.', ' '),
        number_format($diff, $decimals, '.', ' '),
        abs($diff) < self::EPSILON
      );
    }
  }

  /**
   * Выполняет сверку сумм в разрезе годов между D7 и Puls.
   *
   * @param array<int, array<string, mixed>> $checks
   */
  private function verifyYearlySums(
    Connection $legacy,
    array &$checks,
    callable $add,
    string $category,
    string $label,
    string $d7Sql,
    string $d11Sql,
  ): void {
    $d7ByYear = [];
    foreach ($legacy->query($d7Sql)->fetchAll() as $row) {
      $d7ByYear[(int) $row->y] = (float) $row->s;
    }

    $d11ByYear = [];
    foreach ($this->database->query($d11Sql)->fetchAll() as $row) {
      $d11ByYear[(int) $row->y] = (float) $row->s;
    }

    $years = array_unique(array_merge(array_keys($d7ByYear), array_keys($d11ByYear)));
    sort($years);
    $maxYear = (int) date('Y') + 2;
    foreach ($years as $year) {
      if ($year < 2020 || $year > $maxYear) {
        continue;
      }
      $v7 = $d7ByYear[$year] ?? 0.0;
      $v11 = $d11ByYear[$year] ?? 0.0;
      $diff = $v7 - $v11;
      $add(
        $checks,
        $category,
        sprintf('%s — %d г.', $label, $year),
        number_format($v7, 2, '.', ' '),
        number_format($v11, 2, '.', ' '),
        number_format($diff, 2, '.', ' '),
        abs($diff) < self::EPSILON
      );
    }
  }

}
