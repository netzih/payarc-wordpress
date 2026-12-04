<?php

namespace Payarc;

/**
 * Watches the PayArc event log for card testing that never reaches this site.
 *
 * A bot that has the public Hosted Fields Client ID can run stolen cards
 * through PayArc's tokenizer directly: the tokenizer checks each card with
 * the issuer, and the declines show up only in the account's event log, as
 * token.creation.failed. VelocityGuard cannot see them. On 2026-12-01 one
 * account logged 30,457 of these in eight hours while its server saw nothing.
 *
 * check() reads the newest events and returns a summary when failures in
 * the window reach the threshold, once per `repeat_minutes` while the
 * attack lasts. The caller sends the alert.
 */
final class EventMonitor {

  public const FAILURE_TYPES = ['token.creation.failed', 'charge.failure'];

  public const DEFAULTS = [
    'threshold' => 10,
    'window_minutes' => 30,
    'repeat_minutes' => 60,
  ];

  /** Pages of 200 events read at most per check. */
  private const MAX_PAGES = 5;

  private const PAGE_SIZE = 200;

  private GatewayClient $client;

  private VelocityStore $store;

  private array $config;

  /** @var callable(): int */
  private $clock;

  public function __construct(GatewayClient $client, VelocityStore $store, array $config = [], ?callable $clock = NULL) {
    $this->client = $client;
    $this->store = $store;
    $config += self::DEFAULTS;
    $this->config = [
      'threshold' => max(0, (int) $config['threshold']),
      'window_minutes' => max(1, (int) $config['window_minutes']),
      'repeat_minutes' => max(1, (int) $config['repeat_minutes']),
    ];
    $this->clock = $clock ?? static fn(): int => time();
  }

  /**
   * Read recent events and decide whether to alert.
   *
   * @param string $account
   *   Names the account in the store, so two accounts on one site keep
   *   separate state.
   *
   * @return array|null
   *   NULL when there is nothing to report (or the threshold is 0), else a
   *   summary from summarize() plus 'window_minutes' and 'threshold'.
   */
  public function check(string $account = 'default'): ?array {
    if ($this->config['threshold'] <= 0) {
      return NULL;
    }
    $since = $this->now() - 60 * $this->config['window_minutes'];
    $summary = self::summarize($this->recentEvents($since), $since);
    $summary += ['window_minutes' => $this->config['window_minutes'], 'threshold' => $this->config['threshold']];

    if ($summary['count'] < $this->config['threshold']) {
      return NULL;
    }
    $key = $this->stateKey($account);
    $last = (int) ($this->store->get($key)['alerted_at'] ?? 0);
    if ($last > $this->now() - 60 * $this->config['repeat_minutes']) {
      return NULL;
    }
    $this->store->set($key, ['alerted_at' => $this->now()] + $summary, 7 * 86400);
    return $summary;
  }

  /**
   * The last alert sent for an account, for status displays.
   */
  public function lastAlert(string $account = 'default'): ?array {
    return $this->store->get($this->stateKey($account));
  }

  /**
   * Count failures among events created at or after $since.
   *
   * @param array[] $events
   *   Rows from GatewayClient::listEvents().
   *
   * @return array{count: int, first: ?int, last: ?int, reasons: array<string, int>}
   *   'reasons' maps PayArc's wording ("General CardAuth Decline") to a
   *   count, most frequent first.
   */
  public static function summarize(array $events, int $since): array {
    $count = 0;
    $first = NULL;
    $last = NULL;
    $reasons = [];
    foreach ($events as $event) {
      $at = (int) ($event['created_at'] ?? 0);
      if ($at < $since || !in_array($event['type'] ?? '', self::FAILURE_TYPES, TRUE)) {
        continue;
      }
      $count++;
      $first = $first === NULL ? $at : min($first, $at);
      $last = $last === NULL ? $at : max($last, $at);
      $reason = self::reason((string) ($event['description'] ?? ''));
      $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
    }
    arsort($reasons);
    return ['count' => $count, 'first' => $first, 'last' => $last, 'reasons' => $reasons];
  }

  /**
   * "Token creation was unsuccessful. General CardAuth Decline" ->
   * "General CardAuth Decline".
   */
  private static function reason(string $description): string {
    $text = trim(preg_replace('/^.*?\bunsuccessful\.\s*/i', '', $description));
    return $text !== '' ? substr($text, 0, 80) : 'Unknown';
  }

  /**
   * Events newer than $since, reading pages until one reaches back past it.
   */
  private function recentEvents(int $since): array {
    $events = [];
    for ($page = 1; $page <= self::MAX_PAGES; $page++) {
      $result = $this->client->listEvents(self::PAGE_SIZE, $page);
      $events = array_merge($events, $result['rows']);
      $oldest = $result['rows'] ? min(array_map(static fn(array $e): int => (int) ($e['created_at'] ?? 0), $result['rows'])) : 0;
      if (!$result['rows'] || $oldest < $since || ($result['total_pages'] !== NULL && $page >= $result['total_pages'])) {
        break;
      }
    }
    return $events;
  }

  private function stateKey(string $account): string {
    return 'monitor:' . substr(hash('sha256', $account), 0, 32);
  }

  private function now(): int {
    return (int) ($this->clock)();
  }

}
