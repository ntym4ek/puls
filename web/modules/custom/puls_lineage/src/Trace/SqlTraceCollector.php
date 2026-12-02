<?php

declare(strict_types=1);

namespace Drupal\puls_lineage\Trace;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Event\StatementExecutionEndEvent;
use Drupal\Core\Database\Event\StatementExecutionStartEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

//<editor-fold defaultstate="collapsed" desc="Описание: сборщик SQL-запросов и PHP-стека вызовов в реальном времени">
// Назначение: подписывается на событие завершения выполнения SQL-выражения Drupal 11
// (StatementExecutionEndEvent). Во время обычной работы сайта полностью неактивен (нулевой оверхед).
// Включается строго на время выполнения одного административного запроса инспекции виджета.
// Важно: в Drupal 11 для срабатывания StatementExecutionEndEvent должны быть включены оба события
// (StatementExecutionStartEvent и StatementExecutionEndEvent). Внутри обработчика запрещены
// любые обращения к БД во избежание бесконечной рекурсии.
//</editor-fold>

/**
 * Сборщик SQL-трассировки и цепочки вызовов для инспектора виджетов.
 */
final class SqlTraceCollector implements EventSubscriberInterface {

  /**
   * Классы оболочки карточки, чьи служебные запросы не относятся к бизнес-данным виджета.
   *
   * @var array<int, string>
   */
  private const IGNORED_STACK_CLASSES = [
    'Drupal\\puls_widgets\\Widget\\WidgetCardBuilder',
    'Drupal\\puls_widgets\\Manual\\ManualMetricGridService',
    'Drupal\\puls_widgets\\Note\\ReportNoteRepository',
    'Drupal\\puls_core\\Access\\PulsAccessManager',
  ];

  private bool $active = FALSE;

  private bool $wasStartEnabled = FALSE;

  private bool $wasEndEnabled = FALSE;

  /**
   * Накопленные записи о выполненных SQL-запросах.
   *
   * @var array<int, array<string, mixed>>
   */
  private array $entries = [];

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      StatementExecutionEndEvent::class => 'onStatementExecutionEnd',
    ];
  }

  /**
   * Включает перехват SQL-запросов на активном соединении БД.
   */
  public function start(): void {
    $this->entries = [];
    $this->wasStartEnabled = $this->database->isEventEnabled(StatementExecutionStartEvent::class);
    $this->wasEndEnabled = $this->database->isEventEnabled(StatementExecutionEndEvent::class);

    $this->database->enableEvents([
      StatementExecutionStartEvent::class,
      StatementExecutionEndEvent::class,
    ]);
    $this->active = TRUE;
  }

  /**
   * Останавливает перехват, восстанавливает исходные флаги событий и возвращает трассировку.
   *
   * @return array<int, array<string, mixed>>
   */
  public function stop(): array {
    $this->active = FALSE;

    $to_disable = [];
    if (!$this->wasStartEnabled) {
      $to_disable[] = StatementExecutionStartEvent::class;
    }
    if (!$this->wasEndEnabled) {
      $to_disable[] = StatementExecutionEndEvent::class;
    }
    if ($to_disable !== []) {
      $this->database->disableEvents($to_disable);
    }

    $collected = $this->entries;
    $this->entries = [];
    return $collected;
  }

  /**
   * Обрабатывает завершение каждого SQL-выражения при активной трассировке.
   */
  public function onStatementExecutionEnd(StatementExecutionEndEvent $event): void {
    if (!$this->active) {
      return;
    }

    // Фильтруем PHP-стек: оставляем только прикладные классы модулей puls_* (кроме самого puls_lineage).
    $raw_trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 45);
    $puls_stack = [];
    $is_shell_overhead = FALSE;

    foreach ($raw_trace as $frame) {
      $class = (string) ($frame['class'] ?? '');
      if ($class === '' || !str_starts_with($class, 'Drupal\\puls_')) {
        continue;
      }
      if (str_starts_with($class, 'Drupal\\puls_lineage\\')) {
        continue;
      }
      if (in_array($class, self::IGNORED_STACK_CLASSES, TRUE)) {
        $is_shell_overhead = TRUE;
        break;
      }

      $puls_stack[] = [
        'class' => $class,
        'method' => (string) ($frame['function'] ?? ''),
        'file' => (string) ($frame['file'] ?? ''),
        'line' => (int) ($frame['line'] ?? 0),
      ];
    }

    if ($is_shell_overhead || $puls_stack === []) {
      return;
    }

    // Разворачиваем стек от точки входа (SectionBuilder) к методу запроса (DataService / Helper).
    $stack_top_down = array_reverse($puls_stack);

    $this->entries[] = [
      'sql' => $event->queryString,
      'args' => $event->args,
      'elapsed_ms' => round($event->getElapsedTime() * 1000, 2),
      'caller' => $event->caller,
      'stack' => $stack_top_down,
    ];
  }

}
