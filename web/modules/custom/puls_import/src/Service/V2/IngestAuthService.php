<?php

declare(strict_types=1);

namespace Drupal\puls_import\Service\V2;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;
use Symfony\Component\HttpFoundation\Request;

//<editor-fold defaultstate="collapsed" desc="Описание: аутентификация и распаковка входящих запросов API v2">
// Назначение: проверяет доступ к /api/v2/* из 1С и внешних интеграций:
// 1) активность API v2 (puls_import.settings:api_v2_enabled);
// 2) IP-белый список (поддержка одиночных IPv4/IPv6 и CIDR-масок);
// 3) криптографическую подпись HMAC-SHA256 (X-Puls-Timestamp + X-Puls-Signature) с окном +-300 с
//    либо Bearer-токен (Authorization: Bearer <secret>);
// 4) прозрачную распаковку Content-Encoding: gzip с ограничением до 32 МБ.
//</editor-fold>

/**
 * Сервис проверки подписи/токена, IP-фильтрации и gzip-декодирования HTTP Push API v2.
 */
final class IngestAuthService {

  private const MAX_BODY_BYTES = 33554432;
  private const TIMESTAMP_SKEW_SEC = 300;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Извлекает и (при необходимости) распаковывает тело HTTP-запроса.
   */
  public function decodeRequestBody(Request $request): string {
    $raw = (string) $request->getContent();
    if ($raw === '') {
      return '';
    }

    $encoding = strtolower(trim((string) $request->headers->get('Content-Encoding', '')));
    if ($encoding === 'gzip' || str_starts_with($raw, "\x1f\x8b")) {
      $decoded = @gzdecode($raw, self::MAX_BODY_BYTES);
      if ($decoded === FALSE) {
        throw new \RuntimeException('Не удалось распаковать gzip-тело запроса или превышен лимит 32 МБ.');
      }
      return $decoded;
    }

    if (strlen($raw) > self::MAX_BODY_BYTES) {
      throw new \RuntimeException('Размер тела запроса превышает допустимый предел 32 МБ.');
    }

    return $raw;
  }

  /**
   * Выполняет полную аутентификацию запроса (статус API, IP allowlist, HMAC/Bearer).
   *
   * @return array{ok: bool, status: int, error: string, method: string}
   */
  public function authenticate(Request $request, string $rawBody = ''): array {
    $config = $this->configFactory->get('puls_import.settings');
    if (!(bool) ($config->get('api_v2_enabled') ?? TRUE)) {
      return [
        'ok' => FALSE,
        'status' => 503,
        'error' => 'HTTP Push API v2 отключён в настройках модуля puls_import.',
        'method' => 'none',
      ];
    }

    $allowedIpsRaw = (string) (Settings::get('puls_ingest_allowed_ips') ?: ($config->get('api_allowed_ips') ?? ''));
    if (trim($allowedIpsRaw) !== '') {
      $clientIp = (string) ($request->getClientIp() ?? '');
      if (!$this->isIpAllowed($clientIp, $allowedIpsRaw)) {
        return [
          'ok' => FALSE,
          'status' => 403,
          'error' => sprintf('IP-адрес %s не входит в белый список API v2.', $clientIp !== '' ? $clientIp : 'unknown'),
          'method' => 'ip_blocked',
        ];
      }
    }

    $secret = $this->resolveSecret();
    if ($secret === '') {
      return [
        'ok' => FALSE,
        'status' => 503,
        'error' => 'Секрет API v2 не настроен (укажите puls_ingest_secret в settings.php или в настройках импорта).',
        'method' => 'none',
      ];
    }

    // 1. Проверка Bearer-токена.
    $authHeader = trim((string) $request->headers->get('Authorization', ''));
    if (preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) {
      $token = trim($m[1]);
      if ($token !== '' && hash_equals($secret, $token)) {
        return ['ok' => TRUE, 'status' => 200, 'error' => '', 'method' => 'bearer'];
      }
      return ['ok' => FALSE, 'status' => 401, 'error' => 'Недействительный Bearer-токен.', 'method' => 'bearer'];
    }

    // 2. Проверка HMAC-SHA256 подписи (заголовки X-Puls-* или X-*).
    $tsRaw = (string) ($request->headers->get('X-Puls-Timestamp') ?? $request->headers->get('X-Timestamp') ?? '');
    $sig = strtolower(trim((string) ($request->headers->get('X-Puls-Signature') ?? $request->headers->get('X-Signature') ?? '')));
    if ($tsRaw !== '' || $sig !== '') {
      if (!ctype_digit($tsRaw) || $sig === '') {
        return ['ok' => FALSE, 'status' => 401, 'error' => 'Некорректные заголовки X-Puls-Timestamp / X-Puls-Signature.', 'method' => 'hmac'];
      }
      $ts = (int) $tsRaw;
      if (abs(time() - $ts) > self::TIMESTAMP_SKEW_SEC) {
        return ['ok' => FALSE, 'status' => 401, 'error' => 'Просроченная метка времени X-Puls-Timestamp (допуск +-300 с).', 'method' => 'hmac'];
      }

      $bodyHash = hash('sha256', $rawBody);
      $path = $request->getPathInfo();
      $canonical = $ts . "\n" . strtoupper($request->getMethod()) . "\n" . $path . "\n" . $bodyHash;
      $expected = hash_hmac('sha256', $canonical, $secret);

      // Поддержка альтернативного формата 1С без переносов (как в ScreenDataService: path + ts) для GET-запросов.
      $legacyOk = strtoupper($request->getMethod()) === 'GET'
        && hash_equals(hash_hmac('sha256', $path . $ts, $secret), $sig);

      if (hash_equals($expected, $sig) || $legacyOk) {
        return ['ok' => TRUE, 'status' => 200, 'error' => '', 'method' => 'hmac'];
      }

      return ['ok' => FALSE, 'status' => 401, 'error' => 'Неверная HMAC-подпись запроса.', 'method' => 'hmac'];
    }

    return [
      'ok' => FALSE,
      'status' => 401,
      'error' => 'Отсутствуют учётные данные (Authorization: Bearer или X-Puls-Timestamp + X-Puls-Signature).',
      'method' => 'none',
    ];
  }

  /**
   * Возвращает действующий секрет API v2.
   */
  public function resolveSecret(): string {
    $fromSettings = trim((string) Settings::get('puls_ingest_secret', ''));
    if ($fromSettings !== '') {
      return $fromSettings;
    }
    return trim((string) ($this->configFactory->get('puls_import.settings')->get('api_secret') ?? ''));
  }

  /**
   * Проверяет, входит ли IP-адрес клиента в белый список (точные адреса и CIDR).
   */
  private function isIpAllowed(string $clientIp, string $allowlistRaw): bool {
    if ($clientIp === '') {
      return FALSE;
    }
    $entries = preg_split('/[\s,;]+/', trim($allowlistRaw)) ?: [];
    foreach ($entries as $entry) {
      $entry = trim($entry);
      if ($entry === '') {
        continue;
      }
      if ($entry === $clientIp) {
        return TRUE;
      }
      if (str_contains($entry, '/') && $this->ipMatchesCidr($clientIp, $entry)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Проверяет принадлежность IPv4-адреса CIDR-подсети.
   */
  private function ipMatchesCidr(string $ip, string $cidr): bool {
    [$subnet, $bits] = explode('/', $cidr, 2);
    $ipLong = ip2long($ip);
    $subLong = ip2long($subnet);
    $maskBits = (int) $bits;
    if ($ipLong === FALSE || $subLong === FALSE || $maskBits < 0 || $maskBits > 32) {
      return FALSE;
    }
    $mask = $maskBits === 0 ? 0 : (~0 << (32 - $maskBits));
    return ($ipLong & $mask) === ($subLong & $mask);
  }

}
