<?php

namespace Payarc\WordPress;

use Payarc\ClientIdGate;

/**
 * Keeps the Hosted Fields Client ID out of payment pages (Payarc\ClientIdGate).
 *
 * With the gate on (Settings > PayArc, "Keep the Client ID out of the page"),
 * modules give the browser a "session" instead of the Client ID: the
 * admin-ajax action payarc_client_id, which answers after a Cloudflare
 * Turnstile check when keys are set, within per-IP and site-wide limits.
 * Administrators get the Client ID in the page.
 */
final class Gate {

  public const ACTION = 'payarc_client_id';

  private Settings $settings;

  private Gateway $gateway;

  private Velocity $store;

  public function __construct(Settings $settings, Gateway $gateway, Velocity $store) {
    $this->settings = $settings;
    $this->gateway = $gateway;
    $this->store = $store;
  }

  public function hooks(): void {
    add_action('wp_ajax_' . self::ACTION, [$this, 'handle']);
    add_action('wp_ajax_nopriv_' . self::ACTION, [$this, 'handle']);
  }

  public function gated(): bool {
    return $this->settings->gateEnabled() && !$this->exempt();
  }

  /**
   * The Client ID to print in the page: '' when the gate is on.
   */
  public function pageClientId(?string $mode = NULL, ?string $account = NULL): string {
    return $this->gated() ? '' : $this->settings->clientId($mode, $account);
  }

  /**
   * What payarc-hostedfields.js needs to fetch the Client ID, or NULL when
   * the page carries it.
   */
  public function session(?string $mode = NULL, ?string $account = NULL): ?array {
    if (!$this->gated()) {
      return NULL;
    }
    $keys = $this->settings->turnstileKeys();
    return [
      'url' => admin_url('admin-ajax.php'),
      'params' => [
        'action' => self::ACTION,
        'mode' => $mode ?? $this->settings->mode(),
        'account' => Settings::isDefault($account) ? Settings::DEFAULT_ACCOUNT : (string) $account,
      ],
      'turnstileSiteKey' => $keys ? $keys['site'] : '',
      'turnstileScriptUrl' => ClientIdGate::TURNSTILE_SCRIPT_URL,
    ];
  }

  /**
   * admin-ajax payarc_client_id.
   */
  public function handle(): void {
    nocache_headers();
    header('X-Robots-Tag: noindex');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
      wp_send_json(['message' => 'POST only.'], 405);
    }
    $mode = sanitize_key(wp_unslash((string) ($_POST['mode'] ?? '')));
    $mode = in_array($mode, [Settings::MODE_LIVE, Settings::MODE_SANDBOX], TRUE) ? $mode : $this->settings->mode();
    $account = sanitize_key(wp_unslash((string) ($_POST['account'] ?? '')));
    $clientId = $this->settings->hasAccount($account) ? $this->settings->clientId($mode, $account) : '';
    if ($clientId === '') {
      wp_send_json(['message' => __('The payment form is not configured correctly, so no charge was made. Please contact us.', 'payarc-payments')], 404);
    }
    if ($this->exempt()) {
      wp_send_json(['clientId' => $clientId], 200);
    }

    $origin = isset($_SERVER['HTTP_ORIGIN']) ? wp_unslash((string) $_SERVER['HTTP_ORIGIN']) : NULL;
    $referer = isset($_SERVER['HTTP_REFERER']) ? wp_unslash((string) $_SERVER['HTTP_REFERER']) : NULL;
    if (!ClientIdGate::sameSite($origin, $referer, home_url('/'))) {
      $this->refuse(403, ClientIdGate::ORIGIN);
    }

    $ip = $this->gateway->clientIp();
    $gate = $this->guard();
    $reason = $gate->check($ip);
    if ($reason !== NULL) {
      $this->refuse(429, $reason);
    }

    $keys = $this->settings->turnstileKeys();
    if ($keys) {
      $answer = sanitize_text_field(wp_unslash((string) ($_POST[ClientIdGate::TURNSTILE_FIELD] ?? '')));
      $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
      if (!ClientIdGate::verifyTurnstile($keys['secret'], $answer, $ip, $host !== '' ? [$host] : [])) {
        $this->refuse(403, ClientIdGate::HUMAN_CHECK);
      }
    }

    $gate->record($ip);
    wp_send_json(['clientId' => $clientId], 200);
  }

  public function guard(): ClientIdGate {
    return new ClientIdGate($this->store, $this->settings->gate());
  }

  private function refuse(int $status, string $reason): void {
    Log::error('Card form refused the Client ID', [
      'reason' => $reason,
      'ip' => $this->gateway->clientIp(),
      'user_agent' => substr(sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))), 0, 200),
    ]);
    wp_send_json(['message' => ClientIdGate::donorText($reason)], $status);
  }

  private function exempt(): bool {
    $exempt = function_exists('current_user_can') && current_user_can('manage_options');
    return (bool) apply_filters('payarc_payments_velocity_exempt', $exempt);
  }

}
