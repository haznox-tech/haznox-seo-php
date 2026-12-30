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
