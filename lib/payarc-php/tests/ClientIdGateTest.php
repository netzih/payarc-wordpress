<?php

namespace Payarc\Tests;

use PHPUnit\Framework\TestCase;
use Payarc\ArrayVelocityStore;
use Payarc\ClientIdGate;

final class ClientIdGateTest extends TestCase {

  private int $now = 1_800_000_000;

  private function gate(array $config, ArrayVelocityStore $store): ClientIdGate {
    return new ClientIdGate($store, $config, fn(): int => $this->now);
  }

  public function testAnAddressIsRefusedAfterItsLimitUntilTheWindowPasses(): void {
    $store = new ArrayVelocityStore();
    $gate = $this->gate(['ip_limit' => 3, 'site_limit' => 0], $store);
    for ($i = 0; $i < 3; $i++) {
      self::assertNull($gate->check('203.0.113.9'));
      $gate->record('203.0.113.9');
    }
    self::assertSame(ClientIdGate::IP_LIMIT, $gate->check('203.0.113.9'));
    self::assertNull($gate->check('198.51.100.4'));
    $this->now += 3601;
    self::assertNull($gate->check('203.0.113.9'));
  }

  public function testTheSiteLimitRefusesEveryone(): void {
    $store = new ArrayVelocityStore();
    $gate = $this->gate(['ip_limit' => 0, 'site_limit' => 2], $store);
    $gate->record('203.0.113.9');
    $gate->record('198.51.100.4');
    self::assertSame(ClientIdGate::SITE_LIMIT, $gate->check('192.0.2.1'));
  }

  public function testTurnstileAnswerMustSucceedAndComeFromThisSite(): void {
    $sent = NULL;
    $answer = ['success' => TRUE, 'hostname' => 'www.example.org'];
    $transport = function (string $url, string $body) use (&$sent, &$answer): array {
      $sent = [$url, $body];
      return ['status' => 200, 'body' => json_encode($answer)];
    };
    self::assertTrue(ClientIdGate::verifyTurnstile('sec', 'tok', '203.0.113.9', ['example.org'], $transport));
    self::assertSame(ClientIdGate::TURNSTILE_VERIFY_URL, $sent[0]);
    parse_str($sent[1], $fields);
    self::assertSame(['secret' => 'sec', 'response' => 'tok', 'remoteip' => '203.0.113.9'], $fields);

    self::assertFalse(ClientIdGate::verifyTurnstile('sec', 'tok', '', ['other.org'], $transport), 'Wrong hostname.');
    $answer = ['success' => FALSE, 'error-codes' => ['timeout-or-duplicate']];
    self::assertFalse(ClientIdGate::verifyTurnstile('sec', 'tok', '', [], $transport));
    self::assertFalse(ClientIdGate::verifyTurnstile('sec', '', '', [], $transport), 'No answer.');
  }

  public function testOriginMustBeThisSite(): void {
    self::assertTrue(ClientIdGate::sameSite('https://www.example.org', NULL, 'https://example.org/'));
    self::assertTrue(ClientIdGate::sameSite(NULL, 'https://example.org/donate/', 'https://www.example.org'));
    self::assertTrue(ClientIdGate::sameSite(NULL, NULL, 'https://example.org'), 'No header at all is allowed.');
    self::assertFalse(ClientIdGate::sameSite('https://evil.example', 'https://example.org/', 'https://example.org'));
    self::assertFalse(ClientIdGate::sameSite('null', 'https://evil.example/', 'https://example.org'));
  }

}
