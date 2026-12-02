<?php

declare(strict_types=1);

namespace Drupal\puls_operations\Screen;

use Drupal\Core\Database\Connection;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Symfony\Component\HttpFoundation\Request;

//<editor-fold defaultstate="collapsed" desc="Описание: менеджер криптографических токенов и PIN-привязки ТВ-экранов">
// Назначение: управляет таблицей puls_kiosk_token:
//   - прямые токены для ссылок /sc/{code}?k=<token> с фиксацией HttpOnly-cookie;
//   - удалённая привязка ТВ-устройств через 6-значный PIN-код на странице /tv и поллинг;
//   - фильтрация по allowed_ips (одиночные IP и CIDR-маски) и мгновенный отзыв доступа.
//</editor-fold>

/**
 * Сервис управления токенами ТВ-киосков (`puls_kiosk_token`).
 */
final class KioskTokenManager {

  public const COOKIE_TOKEN = 'puls_kiosk_token';
  public const COOKIE_DEVICE = 'puls_kiosk_device';
  private const HANDOFF_COLLECTION = 'puls_kiosk_handoff';
  private const HANDOFF_TTL = 180;
  private const PAIRING_TTL = 1800;

  public function __construct(
    private readonly Connection $database,
    private readonly KeyValueExpirableFactoryInterface $expirableKeyValue,
  ) {}

  /**
   * Создаёт прямой токен доступа для ссылки /sc/{code}?k=<token>.
   *
   * @return array{id: int, device_id: string, token: string, screen_code: string}
   */
  public function createDirectToken(string $screen_code, string $label, string $allowed_ips, int $uid): array {
    $device_id = 'direct_' . bin2hex(random_bytes(8));
    $raw_token = bin2hex(random_bytes(16));
    $now = time();

    $id = (int) $this->database->insert('puls_kiosk_token')
      ->fields([
        'device_id' => $device_id,
        'screen_code' => $screen_code,
        'token_hash' => hash('sha256', $raw_token),
        'pairing_code' => NULL,
        'label' => mb_substr(trim($label) !== '' ? trim($label) : 'Прямая ссылка (' . $screen_code . ')', 0, 255),
        'allowed_ips' => mb_substr(trim($allowed_ips), 0, 255),
        'is_active' => 1,
        'last_seen_at' => 0,
        'created_by' => $uid,
        'created_at' => $now,
      ])
      ->execute();

    return [
      'id' => $id,
      'device_id' => $device_id,
      'token' => $raw_token,
      'screen_code' => $screen_code,
    ];
  }

  /**
   * Создаёт или переиспользует незавершённую сессию PIN-привязки для /tv.
   *
   * @return array{device_id: string, pairing_code: string, formatted_pin: string}
   */
  public function createOrReusePairingSession(?string $existing_device_id = NULL): array {
    $now = time();
    if ($existing_device_id !== NULL && $existing_device_id !== '') {
      $existing = $this->database->select('puls_kiosk_token', 'k')
        ->fields('k', ['id', 'device_id', 'pairing_code', 'created_at'])
        ->condition('k.device_id', $existing_device_id)
        ->condition('k.is_active', 0)
        ->isNotNull('k.pairing_code')
        ->execute()
        ->fetchObject();

      if ($existing && ($now - (int) $existing->created_at) < self::PAIRING_TTL) {
        $pin = (string) $existing->pairing_code;
        return [
          'device_id' => (string) $existing->device_id,
          'pairing_code' => $pin,
          'formatted_pin' => $this->formatPin($pin),
        ];
      }

      // Удаляем протухшую pending-запись для старого device_id.
      $this->database->delete('puls_kiosk_token')
        ->condition('device_id', $existing_device_id)
        ->condition('is_active', 0)
        ->execute();
    }

    $device_id = 'tv_' . bin2hex(random_bytes(8));
    $pin = $this->generateUniquePin();

    $this->database->insert('puls_kiosk_token')
      ->fields([
        'device_id' => $device_id,
        'screen_code' => '',
        'token_hash' => '',
        'pairing_code' => $pin,
        'label' => 'Новый экран /tv',
        'allowed_ips' => '',
        'is_active' => 0,
        'last_seen_at' => 0,
        'created_by' => 0,
        'created_at' => $now,
      ])
      ->execute();

    return [
      'device_id' => $device_id,
      'pairing_code' => $pin,
      'formatted_pin' => $this->formatPin($pin),
    ];
  }

  /**
   * Завершает привязку ТВ-устройства по 6-значному PIN-коду из админки /screens.
   *
   * @return array{id: int, device_id: string, screen_code: string, label: string}|null
   */
  public function pairByPin(string $pin, string $screen_code, string $label, string $allowed_ips, int $uid): ?array {
    $clean_pin = preg_replace('/\D+/', '', $pin) ?? '';
    if (strlen($clean_pin) !== 6) {
      return NULL;
    }

    $now = time();
    $row = $this->database->select('puls_kiosk_token', 'k')
      ->fields('k', ['id', 'device_id', 'created_at'])
      ->condition('k.pairing_code', $clean_pin)
      ->condition('k.is_active', 0)
      ->range(0, 1)
      ->execute()
      ->fetchObject();

    if (!$row || ($now - (int) $row->created_at) >= self::PAIRING_TTL) {
      return NULL;
    }

    $raw_token = bin2hex(random_bytes(16));
    $final_label = mb_substr(trim($label) !== '' ? trim($label) : 'ТВ-панель (' . $screen_code . ')', 0, 255);

    $this->database->update('puls_kiosk_token')
      ->fields([
        'screen_code' => $screen_code,
        'token_hash' => hash('sha256', $raw_token),
        'pairing_code' => NULL,
        'label' => $final_label,
        'allowed_ips' => mb_substr(trim($allowed_ips), 0, 255),
        'is_active' => 1,
        'last_seen_at' => $now,
        'created_by' => $uid,
      ])
      ->condition('id', (int) $row->id)
      ->execute();

    // Одноразовый handoff сырого токена для браузера телевизора, ожидающего на /tv.
    $this->expirableKeyValue->get(self::HANDOFF_COLLECTION)->setWithExpire(
      (string) $row->device_id,
      [
        'token' => $raw_token,
        'screen_code' => $screen_code,
      ],
      self::HANDOFF_TTL,
    );

    return [
      'id' => (int) $row->id,
      'device_id' => (string) $row->device_id,
      'screen_code' => $screen_code,
      'label' => $final_label,
    ];
  }

  /**
   * Проверяет статус привязки для страницы /tv (polling).
   *
   * @return array{status: string, screen_code?: string, token?: string}
   */
  public function pollPairingStatus(string $device_id): array {
    if ($device_id === '') {
      return ['status' => 'expired'];
    }

    $row = $this->database->select('puls_kiosk_token', 'k')
      ->fields('k', ['id', 'screen_code', 'pairing_code', 'is_active', 'created_at'])
      ->condition('k.device_id', $device_id)
      ->execute()
      ->fetchObject();

    if (!$row) {
      return ['status' => 'expired'];
    }

    if ((int) $row->is_active === 1) {
      $store = $this->expirableKeyValue->get(self::HANDOFF_COLLECTION);
      $handoff = $store->get($device_id);
      if (is_array($handoff) && !empty($handoff['token'])) {
        $store->delete($device_id);
        return [
          'status' => 'paired',
          'screen_code' => (string) $handoff['screen_code'],
          'token' => (string) $handoff['token'],
        ];
      }
      return ['status' => 'expired'];
    }

    if ($row->pairing_code !== NULL && (time() - (int) $row->created_at) < self::PAIRING_TTL) {
      return ['status' => 'pending'];
    }

    return ['status' => 'expired'];
  }

  /**
   * Валидирует токен из query-параметра ?k= или cookie HTTP-запроса.
   */
  public function validateRequest(Request $request, string $expected_screen_code = ''): ?object {
    $raw_token = trim((string) $request->query->get('k', ''));
    if ($raw_token === '') {
      $raw_token = trim((string) $request->cookies->get(self::COOKIE_TOKEN, ''));
    }
    if ($raw_token === '') {
      return NULL;
    }

    $client_ip = (string) ($request->getClientIp() ?? '');
    return $this->validateToken($raw_token, $expected_screen_code, $client_ip);
  }

  /**
   * Проверяет токен по хэшу, коду экрана, активности и allowed_ips.
   */
  public function validateToken(string $raw_token, string $expected_screen_code = '', string $client_ip = ''): ?object {
    if ($raw_token === '') {
      return NULL;
    }

    $query = $this->database->select('puls_kiosk_token', 'k')
      ->fields('k')
      ->condition('k.token_hash', hash('sha256', $raw_token))
      ->condition('k.is_active', 1);

    if ($expected_screen_code !== '') {
      $query->condition('k.screen_code', $expected_screen_code);
    }

    $record = $query->range(0, 1)->execute()->fetchObject();
    if (!$record) {
      return NULL;
    }

    $allowed_ips = trim((string) $record->allowed_ips);
    if ($allowed_ips !== '' && !$this->matchIpList($client_ip, $allowed_ips)) {
      return NULL;
    }

    $this->database->update('puls_kiosk_token')
      ->fields(['last_seen_at' => time()])
      ->condition('id', (int) $record->id)
      ->execute();

    return $record;
  }

  /**
   * Возвращает список привязанных и отозванных токенов (без незавершённых PIN).
   *
   * @param string[]|null $screen_codes
   *
   * @return array<int, object>
   */
  public function listTokens(?array $screen_codes = NULL): array {
    $query = $this->database->select('puls_kiosk_token', 'k');
    $query->leftJoin('users_field_data', 'u', 'u.uid = k.created_by');
    $query->fields('k')
      ->addField('u', 'name', 'creator_name');
    $query->condition('k.screen_code', '', '<>');

    if ($screen_codes !== NULL) {
      if ($screen_codes === []) {
        return [];
      }
      $query->condition('k.screen_code', $screen_codes, 'IN');
    }

    $query->orderBy('k.is_active', 'DESC')
      ->orderBy('k.created_at', 'DESC');

    return $query->execute()->fetchAll();
  }

  /**
   * Возвращает запись токена по ID.
   */
  public function loadToken(int $id): ?object {
    $row = $this->database->select('puls_kiosk_token', 'k')
      ->fields('k')
      ->condition('k.id', $id)
      ->execute()
      ->fetchObject();
    return $row ?: NULL;
  }

  /**
   * Отзывает токен в 1 клик (is_active = 0).
   */
  public function revokeToken(int $id): void {
    $this->database->update('puls_kiosk_token')
      ->fields(['is_active' => 0])
      ->condition('id', $id)
      ->execute();
  }

  /**
   * Удаляет запись токена из БД.
   */
  public function deleteToken(int $id): void {
    $this->database->delete('puls_kiosk_token')
      ->condition('id', $id)
      ->execute();
  }

  /**
   * Проверяет вхождение клиентского IP в список адресов / CIDR-подсетей.
   */
  public function matchIpList(string $client_ip, string $allowed_ips): bool {
    if ($client_ip === '') {
      return FALSE;
    }

    $tokens = preg_split('/[\s,;]+/', trim($allowed_ips)) ?: [];
    foreach ($tokens as $rule) {
      $rule = trim($rule);
      if ($rule === '') {
        continue;
      }
      if (!str_contains($rule, '/')) {
        if ($client_ip === $rule) {
          return TRUE;
        }
        continue;
      }

      [$subnet, $bits_raw] = explode('/', $rule, 2);
      $bits = (int) $bits_raw;
      $ip_long = ip2long($client_ip);
      $sub_long = ip2long($subnet);
      if ($ip_long === FALSE || $sub_long === FALSE || $bits < 0 || $bits > 32) {
        continue;
      }
      $mask = $bits === 0 ? 0 : (~((1 << (32 - $bits)) - 1));
      if (($ip_long & $mask) === ($sub_long & $mask)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Генерирует уникальный 6-значный PIN, не пересекающийся с активными pending-сессиями.
   */
  private function generateUniquePin(): string {
    for ($i = 0; $i < 15; $i++) {
      $pin = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
      $exists = $this->database->select('puls_kiosk_token', 'k')
        ->fields('k', ['id'])
        ->condition('k.pairing_code', $pin)
        ->execute()
        ->fetchField();
      if (!$exists) {
        return $pin;
      }
    }
    return str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
  }

  /**
   * Форматирует 6 цифр как `123 456`.
   */
  private function formatPin(string $pin): string {
    return substr($pin, 0, 3) . ' ' . substr($pin, 3, 3);
  }

}
