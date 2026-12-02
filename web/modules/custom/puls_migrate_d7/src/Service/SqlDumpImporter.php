<?php

declare(strict_types=1);

namespace Drupal\puls_migrate_d7\Service;

//<editor-fold defaultstate="collapsed" desc="Описание: потоковый импортер SQL-дампов продакшен-БД">
// Назначение: разворачивает боевой SQL-дамп (.sql или .sql.gz) в отдельную базу MySQL
// для последующей миграции или обновления данных в портале Puls без перегрузки памяти PHP.
//</editor-fold>

/**
 * Сервис развёртывания продакшен-дампа БД Drupal 7 (.sql / .sql.gz) в MySQL.
 */
final class SqlDumpImporter {

  /**
   * Загружает SQL-дамп в целевую базу данных MySQL.
   *
   * @return array<string, mixed>
   *   Параметры подключения к развёрнутой БД и время загрузки.
   */
  public function importDumpToDatabase(
    string $dumpPath,
    string $host = '127.127.126.5',
    int $port = 3306,
    string $dbName = 'dash_prod',
    string $user = 'root',
    string $pass = '',
    bool $recreate = TRUE,
  ): array {
    $started = microtime(TRUE);

    if (!preg_match('/^[a-zA-Z0-9_]+$/', $dbName)) {
      throw new \InvalidArgumentException(sprintf('Недопустимое имя базы данных "%s".', $dbName));
    }
    if ($dumpPath === '' || !is_file($dumpPath) || !is_readable($dumpPath)) {
      throw new \RuntimeException(sprintf('Файл дампа "%s" не найден или недоступен для чтения.', $dumpPath));
    }

    $isGzip = str_ends_with(strtolower($dumpPath), '.gz');
    $dsnServer = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port);
    $pdo = new \PDO($dsnServer, $user, $pass, [
      \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
    ]);

    if ($recreate) {
      $pdo->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $dbName));
    }
    $pdo->exec(sprintf('CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci', $dbName));
    $pdo = NULL;

    $mysqlBinary = $this->findMysqlBinary();
    $statements = 0;

    if ($mysqlBinary !== NULL) {
      $this->importViaMysqlBinary($mysqlBinary, $dumpPath, $isGzip, $host, $port, $dbName, $user, $pass);
    }
    else {
      $statements = $this->importViaPdoStream($dumpPath, $isGzip, $host, $port, $dbName, $user, $pass);
    }

    return [
      'host' => $host,
      'port' => (string) $port,
      'database' => $dbName,
      'username' => $user,
      'password' => $pass,
      'method' => $mysqlBinary !== NULL ? 'mysql-cli' : 'pdo-stream',
      'statements' => $statements,
      'elapsed_sec' => round(microtime(TRUE) - $started, 2),
    ];
  }

  /**
   * Ищет исполняемый файл mysql-клиента в OSPanel6 или системном PATH.
   */
  private function findMysqlBinary(): ?string {
    $candidates = [
      'C:\\OSPanel6\\modules\\MySQL-8.0\\bin\\mysql.exe',
      'C:\\OSPanel6\\modules\\MySQL-8.4\\bin\\mysql.exe',
    ];
    foreach ($candidates as $path) {
      if (is_file($path)) {
        return $path;
      }
    }
    return NULL;
  }

  /**
   * Потоково передаёт .sql или .sql.gz в stdin консольного клиента mysql.
   */
  private function importViaMysqlBinary(
    string $binary,
    string $dumpPath,
    bool $isGzip,
    string $host,
    int $port,
    string $dbName,
    string $user,
    string $pass,
  ): void {
    $cmd = sprintf(
      '"%s" --host=%s --port=%d --user=%s%s --default-character-set=utf8mb4 %s',
      $binary,
      $host,
      $port,
      $user,
      $pass !== '' ? ' --password=' . $pass : '',
      $dbName
    );

    $descriptors = [
      0 => ['pipe', 'r'],
      1 => ['pipe', 'w'],
      2 => ['pipe', 'w'],
    ];
    $process = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($process)) {
      throw new \RuntimeException('Не удалось запустить процесс mysql.exe для загрузки дампа.');
    }

    $handle = $isGzip ? @gzopen($dumpPath, 'rb') : @fopen($dumpPath, 'rb');
    if (!$handle) {
      fclose($pipes[0]);
      fclose($pipes[1]);
      fclose($pipes[2]);
      proc_close($process);
      throw new \RuntimeException(sprintf('Не удалось открыть файл дампа "%s".', $dumpPath));
    }

    fwrite($pipes[0], "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\n");
    while ($isGzip ? !gzeof($handle) : !feof($handle)) {
      $chunk = $isGzip ? gzread($handle, 1048576) : fread($handle, 1048576);
      if ($chunk !== FALSE && $chunk !== '') {
        fwrite($pipes[0], $chunk);
      }
    }
    fwrite($pipes[0], "\nSET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n");

    $isGzip ? gzclose($handle) : fclose($handle);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0) {
      throw new \RuntimeException(sprintf(
        'Ошибка импорта SQL-дампа через mysql (код %d): %s',
        $exitCode,
        trim((string) $stderr ?: (string) $stdout)
      ));
    }
  }

  /**
   * Запасной потоковый разборщик SQL для окружений без консольного mysql.
   */
  private function importViaPdoStream(
    string $dumpPath,
    bool $isGzip,
    string $host,
    int $port,
    string $dbName,
    string $user,
    string $pass,
  ): int {
    $dsnDb = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $dbName);
    $pdo = new \PDO($dsnDb, $user, $pass, [
      \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
    ]);
    $pdo->exec('SET NAMES utf8mb4');
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    $pdo->exec('SET UNIQUE_CHECKS=0');

    $handle = $isGzip ? @gzopen($dumpPath, 'rb') : @fopen($dumpPath, 'rb');
    if (!$handle) {
      throw new \RuntimeException(sprintf('Не удалось открыть файл дампа "%s".', $dumpPath));
    }

    $delimiter = ';';
    $buffer = '';
    $inSingle = FALSE;
    $inDouble = FALSE;
    $inBacktick = FALSE;
    $escaped = FALSE;
    $count = 0;

    while ($isGzip ? !gzeof($handle) : !feof($handle)) {
      $line = $isGzip ? gzgets($handle) : fgets($handle);
      if ($line === FALSE) {
        break;
      }

      if (!$inSingle && !$inDouble && !$inBacktick) {
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
          continue;
        }
        if (preg_match('/^DELIMITER\s+(\S+)/i', $trimmed, $m)) {
          $delimiter = $m[1];
          continue;
        }
      }

      $len = strlen($line);
      $delimLen = strlen($delimiter);
      for ($i = 0; $i < $len; $i++) {
        $ch = $line[$i];
        $buffer .= $ch;

        if ($escaped) {
          $escaped = FALSE;
          continue;
        }
        if (($inSingle || $inDouble) && $ch === '\\') {
          $escaped = TRUE;
          continue;
        }
        if (!$inDouble && !$inBacktick && $ch === "'") {
          $inSingle = !$inSingle;
          continue;
        }
        if (!$inSingle && !$inBacktick && $ch === '"') {
          $inDouble = !$inDouble;
          continue;
        }
        if (!$inSingle && !$inDouble && $ch === '`') {
          $inBacktick = !$inBacktick;
          continue;
        }

        if (!$inSingle && !$inDouble && !$inBacktick && $delimLen > 0) {
          if (substr($buffer, -$delimLen) === $delimiter) {
            $sql = trim(substr($buffer, 0, -$delimLen));
            $buffer = '';
            if ($sql !== '') {
              $pdo->exec($sql);
              $count++;
            }
          }
        }
      }
    }

    $leftover = trim($buffer);
    if ($leftover !== '') {
      $pdo->exec($leftover);
      $count++;
    }

    $isGzip ? gzclose($handle) : fclose($handle);
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    $pdo->exec('SET UNIQUE_CHECKS=1');

    return $count;
  }

}
