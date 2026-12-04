<?php

namespace Payarc;

/**
 * Keeps the Hosted Fields Client ID out of the page source.
 *
 * PayArc's tokenizer checks each card with the issuer, so anyone holding a
 * merchant's Client ID can test stolen cards against it without touching the
 * merchant's server. Printing the Client ID in every page hands it to any
 * scraper. With the gate, the page holds no Client ID; the card form asks
 * the site for it (a POST), and the site answers only after an optional
 * Cloudflare Turnstile check, within per-IP and site-wide limits.
 *
 * This raises the cost of getting the Client ID; it cannot take it back
 * from someone who already has it (rotate it at PayArc for that), and a
 * determined attacker can still pass one check. The real fix is on PayArc's
 * side: origin-bound Client IDs or per-session tokens.
 */
final class ClientIdGate {

  public const IP_LIMIT = 'ip';

  public const SITE_LIMIT = 'site';

  public const HUMAN_CHECK = 'human';

  public const ORIGIN = 'origin';

  public const DEFAULTS = [
    'ip_limit' => 10,
    'site_limit' => 100,
    'window_minutes' => 60,
  ];

  public const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

  public const TURNSTILE_SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

  /** The POST field the card form sends the Turnstile answer in. */
  public const TURNSTILE_FIELD = 'cf-turnstile-response';

  private const SITE = 'gate:site';

  private VelocityStore $store;

  private array $config;

  /** @var callable(): int */
  private $clock;

  public function __construct(VelocityStore $store, array $config = [], ?callable $clock = NULL) {
    $this->store = $store;
    $config += self::DEFAULTS;
    $this->config = [
      'ip_limit' => max(0, (int) $config['ip_limit']),
      'site_limit' => max(0, (int) $config['site_limit']),
      'window_minutes' => max(1, (int) $config['window_minutes']),
    ];
    $this->clock = $clock ?? static fn(): int => time();
  }

  /**
   * Whether the Client ID may be handed out now.
   *
   * @return string|null
   *   NULL to go ahead, else IP_LIMIT or SITE_LIMIT.
   */
  public function check(string $ip): ?string {
    if ($this->config['site_limit'] > 0 && count($this->recent(self::SITE)) >= $this->config['site_limit']) {
      return self::SITE_LIMIT;
    }
    if ($ip !== '' && $this->config['ip_limit'] > 0 && count($this->recent($this->ipKey($ip))) >= $this->config['ip_limit']) {
      return self::IP_LIMIT;
    }
    return NULL;
  }

  /**
   * Count one Client ID handed out.
   */
  public function record(string $ip): void {
    if ($ip !== '' && $this->config['ip_limit'] > 0) {
      $this->append($this->ipKey($ip), $this->config['ip_limit']);
    }
    if ($this->config['site_limit'] > 0) {
      $this->append(self::SITE, $this->config['site_limit']);
    }
  }

  public function config(): array {
    return $this->config;
  }

  /**
   * Ask Cloudflare whether a Turnstile answer is genuine and unused.
   *
   * @param string[] $hostnames
   *   When given, the answer must come from a page on one of these hosts.
   * @param callable|null $transport
   *   fn(string $url, string $body): array{status: int, body: string}, for
   *   tests.
   */
  public static function verifyTurnstile(string $secret, string $token, string $ip = '', array $hostnames = [], ?callable $transport = NULL): bool {
    $secret = trim($secret);
    $token = trim($token);
    if ($secret === '' || $token === '' || strlen($token) > 4096) {
      return FALSE;
    }
    $body = http_build_query(array_filter(['secret' => $secret, 'response' => $token, 'remoteip' => $ip], 'strlen'));
    $result = $transport ? $transport(self::TURNSTILE_VERIFY_URL, $body) : self::post(self::TURNSTILE_VERIFY_URL, $body);
    if ((int) ($result['status'] ?? 0) !== 200) {
      return FALSE;
    }
    $data = json_decode((string) ($result['body'] ?? ''), TRUE);
    if (!is_array($data) || ($data['success'] ?? FALSE) !== TRUE) {
      return FALSE;
    }
    if ($hostnames) {
      $host = self::bareHost((string) ($data['hostname'] ?? ''));
      $allowed = array_map([self::class, 'bareHost'], $hostnames);
      return $host !== '' && in_array($host, $allowed, TRUE);
    }
    return TRUE;
  }

  /**
   * Whether a request's Origin (or, without one, Referer) header names this
   * site. Browsers always send Origin on a cross-site POST; a request with
   * neither header is allowed, since some privacy tools strip both.
   */
  public static function sameSite(?string $origin, ?string $referer, string $siteUrl): bool {
    $site = self::bareHost((string) parse_url($siteUrl, PHP_URL_HOST));
    $from = trim((string) $origin) !== '' && strtolower(trim((string) $origin)) !== 'null' ? (string) $origin : (string) $referer;
    if (trim($from) === '') {
      return TRUE;
    }
    $host = self::bareHost((string) parse_url($from, PHP_URL_HOST));
    return $site !== '' && $host === $site;
  }

  /**
   * Payer wording for a refusal. Says nothing about limits.
   */
  public static function donorText(string $reason): string {
    return match ($reason) {
      self::HUMAN_CHECK => DonorMessage::translate('We could not confirm this is a person and not an automated program. Please reload the page and try again.'),
      default => DonorMessage::translate('The card form is not available right now. Please try again later or contact us.'),
    };
  }

  private static function bareHost(string $host): string {
    $host = strtolower(trim($host, " \t."));
    return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
  }

  private static function post(string $url, string $body): array {
    if (!function_exists('curl_init')) {
      return ['status' => 0, 'body' => ''];
    }
    $curl = curl_init($url);
    curl_setopt_array($curl, [
      CURLOPT_POST => TRUE,
      CURLOPT_POSTFIELDS => $body,
      CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
      CURLOPT_RETURNTRANSFER => TRUE,
      CURLOPT_CONNECTTIMEOUT => 5,
      CURLOPT_TIMEOUT => 10,
      CURLOPT_SSL_VERIFYPEER => TRUE,
      CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = curl_exec($curl);
    if ($response === FALSE) {
      return ['status' => 0, 'body' => ''];
    }
    return ['status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => (string) $response];
  }

  private function append(string $key, int $keep): void {
    $times = $this->recent($key);
    $times[] = $this->now();
    $this->store->set($key, array_slice($times, -$keep), 60 * $this->config['window_minutes']);
  }

  private function recent(string $key): array {
    $since = $this->now() - 60 * $this->config['window_minutes'];
    return array_values(array_filter(array_map('intval', $this->store->get($key) ?? []), static fn(int $t): bool => $t > $since));
  }

  private function ipKey(string $ip): string {
    return 'gate:ip:' . substr(hash('sha256', strtolower(trim($ip))), 0, 32);
  }

  private function now(): int {
    return (int) ($this->clock)();
  }

}
