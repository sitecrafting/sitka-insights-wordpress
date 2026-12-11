<?php

/**
 * Sitka\Plugin\VerificationPass class
 *
 * @copyright 2026 SiteCrafting, Inc.
 */

namespace Sitka\Plugin;

/**
 * Stateless, signed "this browser passed a spam-mitigation check" pass.
 *
 * The pass value has the form "<expiry>.<signature>", where the signature is
 * an HMAC-SHA256 of the expiry and a hash of the browser's User-Agent, keyed
 * with a server-side secret. Nothing is stored on the server: verifying a pass
 * only requires recomputing the signature.
 *
 * This class is deliberately free of WordPress function calls so it can be
 * unit tested in isolation. See Sitka\issue_verified_pass() and
 * Sitka\has_verified_pass() in wp-api.php for the WordPress glue.
 */
class VerificationPass {
  const SIGNATURE_PREFIX = 'sitka-verified';

  /**
   * Create a signed pass value.
   *
   * @param int $expires Unix timestamp at which the pass stops being valid
   * @param string $user_agent The User-Agent header of the browser the pass is for
   * @param string $secret Server-side signing secret
   * @return string
   */
  public static function sign(int $expires, string $user_agent, string $secret) : string {
    return $expires . '.' . static::signature($expires, $user_agent, $secret);
  }

  /**
   * Whether the given pass value is well-formed, unexpired, bound to the
   * given User-Agent, and signed with the given secret.
   *
   * @param string $value The raw pass value (e.g. from a cookie)
   * @param string $user_agent The User-Agent header of the current request
   * @param string $secret Server-side signing secret
   * @param int $now Current Unix timestamp
   * @return bool
   */
  public static function verify(string $value, string $user_agent, string $secret, int $now) : bool {
    return static::status($value, $user_agent, $secret, $now) === 'valid';
  }

  /**
   * Why a pass value is or isn't valid, for debugging. One of:
   *
   * * valid
   * * missing (empty value)
   * * malformed
   * * expired
   * * bad-signature (different browser/User-Agent, tampered, or rotated secret)
   *
   * @param string $value The raw pass value (e.g. from a cookie)
   * @param string $user_agent The User-Agent header of the current request
   * @param string $secret Server-side signing secret
   * @param int $now Current Unix timestamp
   * @return string
   */
  public static function status(string $value, string $user_agent, string $secret, int $now) : string {
    if ($value === '') {
      return 'missing';
    }

    $expires = static::expiry($value);
    if ($expires === null) {
      return 'malformed';
    }

    if ($expires <= $now) {
      return 'expired';
    }

    $parts = explode('.', $value, 2);

    return hash_equals(static::signature($expires, $user_agent, $secret), $parts[1])
      ? 'valid'
      : 'bad-signature';
  }

  /**
   * Parse the expiry timestamp out of a pass value, without checking the
   * signature. Returns null for malformed values.
   *
   * @param string $value
   * @return int|null
   */
  public static function expiry(string $value) {
    if (!preg_match('/^(\d{1,12})\.([a-f0-9]{64})$/', $value, $matches)) {
      return null;
    }

    return (int) $matches[1];
  }

  protected static function signature(int $expires, string $user_agent, string $secret) : string {
    $payload = implode('|', [
      static::SIGNATURE_PREFIX,
      $expires,
      hash('sha256', $user_agent),
    ]);

    return hash_hmac('sha256', $payload, $secret);
  }
}
