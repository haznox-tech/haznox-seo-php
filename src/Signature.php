<?php

declare(strict_types=1);

namespace Haznox\Seo;

/**
 * HCP v1 request signing (HAZNOX_SITE_INTEGRATION.md B2).
 *
 * signature = "sha256=" . hex(HMAC-SHA256(secret, ts.nonce.METHOD.target.sha256hex(body)))
 * where target is the path plus query string exactly as sent.
 */
final class Signature
{
    public const TIMESTAMP = 'x-haznox-timestamp';
    public const NONCE = 'x-haznox-nonce';
    public const SIGNATURE = 'x-haznox-signature';
    public const SITE = 'x-haznox-site';
    public const IDEMPOTENCY = 'idempotency-key';
    public const MAX_SKEW = 300;
    public const NONCE_TTL = 600;

    public static function canonical(string $ts, string $nonce, string $method, string $target, string $body): string
    {
        return $ts . '.' . $nonce . '.' . strtoupper($method) . '.' . $target . '.' . hash('sha256', $body);
    }

    public static function compute(string $secret, string $ts, string $nonce, string $method, string $target, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', self::canonical($ts, $nonce, $method, $target, $body), $secret);
    }

    /** @return array<string, string> headers to send */
    public static function sign(string $secret, string $method, string $target, string $body, ?int $now = null): array
    {
        $ts = (string) ($now ?? time());
        $nonce = bin2hex(random_bytes(16));
        return [
            self::TIMESTAMP => $ts,
            self::NONCE => $nonce,
            self::SIGNATURE => self::compute($secret, $ts, $nonce, $method, $target, $body),
        ];
    }

    /** sha256 hex of a configured site secret, stored with every rotated secret. */
    public static function fingerprint(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** Shortest secret the SDK will sign or verify with; Haznox issues 43-character secrets. */
    public const MIN_SECRET_LENGTH = 32;

    /**
     * Whether a rotated secret in the store has been revoked: the site's
     * configured HAZNOX_SITE_SECRET differs from the one the state was written
     * under. A state with no fingerprint (written by 1.0.0) is not revoked: the
     * handler keeps its rotated secret and records the current fingerprint on
     * first read, so the env secret Haznox rotated away from never comes back.
     *
     * @param array<string, mixed> $state
     */
    public static function stateRevoked(array $state, string $configured): bool
    {
        $fingerprint = $state['configured_fingerprint'] ?? null;
        return $configured !== '' && is_string($fingerprint) && !hash_equals($fingerprint, self::fingerprint($configured));
    }

    /**
     * @param list<string> $secrets current secret first, then a rotated-out one still in its grace period
     * @param array<string, string> $headers lower-cased header names
     * @return array{ok: bool, reason: ?string, nonce: ?string, secret_index?: int} secret_index 0 is the current secret
     */
    public static function verify(array $secrets, array $headers, string $method, string $target, string $body, ?int $now = null): array
    {
        $ts = $headers[self::TIMESTAMP] ?? '';
        $nonce = $headers[self::NONCE] ?? '';
        $given = $headers[self::SIGNATURE] ?? '';
        if ($ts === '' || $nonce === '' || $given === '') {
            return ['ok' => false, 'reason' => 'unsigned', 'nonce' => null];
        }
        if (!ctype_digit($ts) || abs(($now ?? time()) - (int) $ts) > self::MAX_SKEW) {
            return ['ok' => false, 'reason' => 'expired', 'nonce' => null];
        }
        if (strlen($nonce) > 128) {
            return ['ok' => false, 'reason' => 'bad_signature', 'nonce' => null];
        }
        foreach ($secrets as $index => $secret) {
            if ($secret !== '' && hash_equals(self::compute($secret, $ts, $nonce, $method, $target, $body), $given)) {
                return ['ok' => true, 'reason' => null, 'nonce' => $nonce, 'secret_index' => $index];
            }
        }
        return ['ok' => false, 'reason' => 'bad_signature', 'nonce' => null];
    }
}
