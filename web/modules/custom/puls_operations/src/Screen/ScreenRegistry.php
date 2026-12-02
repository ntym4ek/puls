<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Screen;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\puls_core\Access\PulsAccessManager;

//<editor-fold defaultstate="collapsed" desc="Описание: реестр зарегистрированных инфоэкранов (ТВ-киосков)">
// Назначение: хранит декларативное описание ТВ-панелей (/sc/{code}) с жёсткой привязкой
// к конкретной компании (company_code) и списком отображаемых аналитических категорий.
// Расширяется через hook_puls_screens_alter().
//</editor-fold>

/**
 * Реестр инфоэкранов и ТВ-панелей портала «Пульс».
 */
final class ScreenRegistry {

  /**
   * Локальный кэш списка экранов.
   *
   * @var array<string, array<string, mixed>>|null
   */
  private ?array $screensCache = NULL;

  public function __construct(
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly PulsAccessManager $accessManager,
  ) {}

  /**
   * Возвращает все зарегистрированные инфоэкраны.
   *
   * @return array<string, array<string, mixed>>
   */
  public function getAll(): array {
    if ($this->screensCache === NULL) {
      $screens = [
        'prod' => [
          'code' => 'prod',
          'company_code' => 'ah',
          'title' => 'План производства (Агрохимикат)',
          'subtitle' => 'Оперативное табло цеха из 1С (автообновление каждые 60 сек.)',
          'refresh_seconds' => 60,
          'categories' => ['Производство', 'Оперативный выпуск 1С'],
        ],
        'sm' => [
          'code' => 'sm',
          'company_code' => 'sm',
          'title' => 'Смола — производственная панель',
          'subtitle' => 'Отгрузки, сезонность, ДС и выпуск продукции (автообновление каждые 5 мин.)',
          'refresh_seconds' => 300,
          'categories' => ['Производство', 'Продажи и маржа', 'Деньги и бюджеты'],
        ],
      ];

      $this->moduleHandler->alter('puls_screens', $screens);
      $this->screensCache = $screens;
    }

    return $this->screensCache;
  }

  /**
   * Возвращает описание экрана по его коду или NULL.
   *
   * @return array<string, mixed>|null
   */
  public function get(string $code): ?array {
    $all = $this->getAll();
    return $all[$code] ?? NULL;
  }

  /**
   * Возвращает инфоэкраны, привязанные к указанному коду компании.
   *
   * @return array<string, array<string, mixed>>
   */
  public function getByCompanyCode(string $company_code): array {
    return array_filter(
      $this->getAll(),
      static fn(array $screen): bool => (string) ($screen['company_code'] ?? '') === $company_code,
    );
  }

  /**
   * Возвращает инфоэкраны, доступные пользователю по его разрешённым предприятиям.
   *
   * @return array<string, array<string, mixed>>
   */
  public function getAllowedForAccount(AccountInterface $account): array {
    if ($this->accessManager->isAdmin($account)) {
      return $this->getAll();
    }

    $allowed_codes = [];
    foreach ($this->accessManager->getAllowedCompanies($account) as $company) {
      $allowed_codes[(string) $company->code] = TRUE;
    }

    return array_filter(
      $this->getAll(),
      static fn(array $screen): bool => isset($allowed_codes[(string) ($screen['company_code'] ?? '')]),
    );
  }

}
