<?php

namespace Payarc\Tests;

use PHPUnit\Framework\TestCase;
use Payarc\ArrayVelocityStore;
use Payarc\EventMonitor;
use Payarc\GatewayClient;

final class EventMonitorTest extends TestCase {

  private int $now = 1_800_000_000;

  /** @var array[] Event rows the fake API serves, newest first. */
  private array $events = [];

  /** @var string[] URLs requested. */
  private array $urls = [];

  private function client(): GatewayClient {
    return new GatewayClient('secret-token', GatewayClient::SANDBOX_URL, function (string $method, string $url): array {
      $this->urls[] = $url;
      parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
      $limit = (int) $query['limit'];
      $page = (int) $query['page'];
      $rows = array_slice($this->events, ($page - 1) * $limit, $limit);
      return ['status' => 200, 'body' => json_encode([
        'data' => $rows,
        'meta' => ['pagination' => ['total_pages' => max(1, (int) ceil(count($this->events) / $limit))]],
      ])];
    });
  }

  private function monitor(array $config = [], ?ArrayVelocityStore $store = NULL): EventMonitor {
    return new EventMonitor($this->client(), $store ?? new ArrayVelocityStore(), $config, fn(): int => $this->now);
  }

  private function failures(int $count, int $secondsAgo, string $reason = 'General CardAuth Decline'): void {
    for ($i = 0; $i < $count; $i++) {
      $this->events[] = ['type' => 'token.creation.failed', 'created_at' => $this->now - $secondsAgo - $i, 'description' => 'Token creation was unsuccessful. ' . $reason];
    }
  }

  public function testFailuresBelowTheThresholdAreNotReported(): void {
    $this->failures(9, 60);
    self::assertNull($this->monitor(['threshold' => 10])->check());
  }

  public function testAnAttackIsReportedOnceUntilTheRepeatIntervalPasses(): void {
    $this->events[] = ['type' => 'charge.created', 'created_at' => $this->now - 30, 'description' => 'Payment of USD 18.00 is created'];
    $this->failures(12, 60);
    $this->failures(3, 120, 'Suspected Fraud');
    $store = new ArrayVelocityStore();

    $alert = $this->monitor(['threshold' => 10], $store)->check('acct');
    self::assertSame(15, $alert['count']);
    self::assertSame(['General CardAuth Decline' => 12, 'Suspected Fraud' => 3], $alert['reasons']);
    self::assertSame($this->now - 122, $alert['first']);
    self::assertSame($this->now - 60, $alert['last']);

    $this->now += 600;
    self::assertNull($this->monitor(['threshold' => 10], $store)->check('acct'), 'No second alert within the repeat interval.');
    self::assertNotNull($this->monitor(['threshold' => 10], $store)->check('other'), 'Accounts keep separate state.');

    $this->now += 3600;
    $this->failures(10, 60);
    self::assertSame(10, $this->monitor(['threshold' => 10, 'window_minutes' => 30], $store)->check('acct')['count'], 'Old failures leave the window.');
  }

  public function testFailuresOutsideTheWindowDoNotCount(): void {
    $this->failures(50, 31 * 60);
    self::assertNull($this->monitor(['threshold' => 10, 'window_minutes' => 30])->check());
  }

  public function testPagingStopsOnceAPageReachesPastTheWindow(): void {
    $this->failures(450, 10);
    $this->failures(100, 3600);
    $alert = $this->monitor(['threshold' => 10, 'window_minutes' => 30])->check();
    self::assertSame(450, $alert['count']);
    self::assertCount(3, $this->urls);
    self::assertStringContainsString('/v1/events?limit=200&page=1', $this->urls[0]);
  }

  public function testAThresholdOfZeroIsOffAndAsksNothing(): void {
    $this->failures(100, 10);
    self::assertNull($this->monitor(['threshold' => 0])->check());
    self::assertSame([], $this->urls);
  }

}
