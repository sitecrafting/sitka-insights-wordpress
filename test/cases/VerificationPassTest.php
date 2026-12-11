<?php

/**
 * Verification pass tests
 *
 * @copyright 2026 SiteCrafting, Inc.
 */

namespace Sitka\Plugin;

use PHPUnit\Framework\TestCase;

class VerificationPassTest extends TestCase {
  const SECRET = 'test-secret';
  const UA     = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) Safari/605.1.15';
  const NOW    = 1764600000;

  public function test_valid_pass_verifies() {
    $pass = VerificationPass::sign(self::NOW + 3600, self::UA, self::SECRET);

    $this->assertTrue(VerificationPass::verify($pass, self::UA, self::SECRET, self::NOW));
  }

  public function test_expired_pass_fails() {
    $pass = VerificationPass::sign(self::NOW - 1, self::UA, self::SECRET);

    $this->assertFalse(VerificationPass::verify($pass, self::UA, self::SECRET, self::NOW));
  }

  public function test_pass_expiring_now_fails() {
    $pass = VerificationPass::sign(self::NOW, self::UA, self::SECRET);

    $this->assertFalse(VerificationPass::verify($pass, self::UA, self::SECRET, self::NOW));
  }

  public function test_tampered_expiry_fails() {
    $pass = VerificationPass::sign(self::NOW + 3600, self::UA, self::SECRET);
    [, $sig] = explode('.', $pass);
    $tampered = (self::NOW + 999999) . '.' . $sig;

    $this->assertFalse(VerificationPass::verify($tampered, self::UA, self::SECRET, self::NOW));
  }

  public function test_tampered_signature_fails() {
    $pass = VerificationPass::sign(self::NOW + 3600, self::UA, self::SECRET);
    $tampered = substr($pass, 0, -1) . (substr($pass, -1) === 'a' ? 'b' : 'a');

    $this->assertFalse(VerificationPass::verify($tampered, self::UA, self::SECRET, self::NOW));
  }

  public function test_different_user_agent_fails() {
    $pass = VerificationPass::sign(self::NOW + 3600, self::UA, self::SECRET);

    $this->assertFalse(VerificationPass::verify($pass, 'curl/8.4.0', self::SECRET, self::NOW));
  }

  public function test_different_secret_fails() {
    $pass = VerificationPass::sign(self::NOW + 3600, self::UA, self::SECRET);

    $this->assertFalse(VerificationPass::verify($pass, self::UA, 'rotated-secret', self::NOW));
  }

  /**
   * @dataProvider malformed_values
   */
  public function test_malformed_values_fail(string $value) {
    $this->assertFalse(VerificationPass::verify($value, self::UA, self::SECRET, self::NOW));
    $this->assertNull(VerificationPass::expiry($value));
  }

  public function malformed_values() : array {
    return [
      'empty'          => [''],
      'no dot'         => ['1764603600'],
      'no signature'   => ['1764603600.'],
      'short sig'      => ['1764603600.abc123'],
      'non-hex sig'    => ['1764603600.' . str_repeat('z', 64)],
      'non-numeric'    => ['tomorrow.' . str_repeat('a', 64)],
      'extra segment'  => ['1764603600.' . str_repeat('a', 64) . '.x'],
    ];
  }

  public function test_status_reasons() {
    $valid = VerificationPass::sign(self::NOW + 3600, self::UA, self::SECRET);

    $this->assertSame('valid', VerificationPass::status($valid, self::UA, self::SECRET, self::NOW));
    $this->assertSame('missing', VerificationPass::status('', self::UA, self::SECRET, self::NOW));
    $this->assertSame('malformed', VerificationPass::status('nope', self::UA, self::SECRET, self::NOW));
    $this->assertSame('expired', VerificationPass::status(
      VerificationPass::sign(self::NOW - 1, self::UA, self::SECRET),
      self::UA,
      self::SECRET,
      self::NOW
    ));
    $this->assertSame('bad-signature', VerificationPass::status($valid, 'curl/8.4.0', self::SECRET, self::NOW));
    $this->assertSame('bad-signature', VerificationPass::status($valid, self::UA, 'rotated', self::NOW));
  }

  public function test_expiry_parses_valid_value() {
    $pass = VerificationPass::sign(self::NOW + 3600, self::UA, self::SECRET);

    $this->assertSame(self::NOW + 3600, VerificationPass::expiry($pass));
  }
}
