<?php

declare(strict_types=1);

namespace Haznox\Seo;

use RuntimeException;

/** Site -> Haznox: pairing and signed webhooks. Uses curl when present, else streams. */
final class Client
{
    public const DEFAULT_API = 'https://media.haznox.in';

    /**
     * Exchange the owner's one-time pairing code. Store the returned values as env vars, never in git.
     *
     * @return array{site_id: string, secret: string, webhook_url: string}
     */
    public static function pair(string $code, string $siteUrl, ?string $apiUrl = null, string $basePath = '/api/haznox/v1', string $stack = 'php'): array
    {
        $api = rtrim($apiUrl ?? (getenv('HAZNOX_API_URL') ?: self::DEFAULT_API), '/');
        $body = json_encode(['code' => $code, 'site_url' => $siteUrl, 'base_path' => $basePath, 'stack' => $stack], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [$status, $response] = self::post($api . '/api/v1/public/hcp/pair', $body, []);
        $data = json_decode($response, true);
        if ($status !== 200 || !is_array($data)) {
            $error = is_array($data) && is_array($data['error'] ?? null) ? ($data['error']['message'] ?? null) : null;
            $detail = $error ?? (is_array($data) ? ($data['detail'] ?? $data['message'] ?? null) : null);
            throw new RuntimeException('Pairing failed: ' . (is_string($detail) ? $detail : 'HTTP ' . $status));
        }
        $field = static function (string $name, int $min = 1) use ($data): string {
            $value = $data[$name] ?? null;
            // Single-line, printable: these values go straight into a config file.
            if (!is_string($value) || strlen($value) < $min || preg_match('/[\s\x00-\x1f\x7f]/', $value)) {
                throw new RuntimeException("Pairing failed: Haznox sent an invalid {$name}. Try again with a new pairing code.");
            }
            return $value;
        };
        return ['site_id' => $field('site_id'), 'secret' => $field('secret', Signature::MIN_SECRET_LENGTH), 'webhook_url' => $field('webhook_url')];
    }

    /**
     * Tell Haznox a page changed outside Haznox, or a deploy finished.
     *
     * @param array{event: string, url?: string, urls?: list<string>, page_id?: string, commit?: string} $event
     */
    public static function sendEvent(array $event, ?string $siteId = null, ?string $secret = null, ?string $webhookUrl = null, ?StoreInterface $store = null): void
    {
        $siteId ??= (string) getenv('HAZNOX_SITE_ID');
        $configured = $secret ?? (string) getenv('HAZNOX_SITE_SECRET');
        $state = $store?->getSecretState();
        // A changed HAZNOX_SITE_SECRET revokes the rotated secret here too (see Handler::secrets()).
        $status = $state === null ? 'revoked' : Signature::stateStatus($state, $configured);
        if ($status === 'unknown') {
            throw new RuntimeException("The stored Haznox secret doesn't match HAZNOX_SITE_SECRET. Clear it and pair again (see the README).");
        }
        $secret = ($state !== null && $status === 'current') ? (string) $state['secret'] : $configured;
        $webhookUrl ??= getenv('HAZNOX_WEBHOOK_URL') ?: rtrim(getenv('HAZNOX_API_URL') ?: self::DEFAULT_API, '/') . '/api/v1/public/hcp/webhook';
        if ($siteId === '' || $secret === '') {
            throw new RuntimeException('HAZNOX_SITE_ID and HAZNOX_SITE_SECRET are required to send events.');
        }
        $body = json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $parts = parse_url($webhookUrl);
        $target = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $headers = Signature::sign($secret, 'POST', $target, $body) + [Signature::SITE => $siteId];
        [$status] = self::post($webhookUrl, $body, $headers);
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('Haznox refused the event: HTTP ' . $status);
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: string}
     */
    private static function post(string $url, string $body, array $headers): array
    {
        $lines = ['Content-Type: application/json'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $lines, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
            $response = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            return [$status, is_string($response) ? $response : ''];
        }
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $lines), 'content' => $body, 'ignore_errors' => true, 'timeout' => 20]]);
        $response = (string) @file_get_contents($url, false, $context);
        $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s?/', $http_response_header[0], $m) === 1 ? (int) $m[1] : 0;
        return [$status, $response];
    }
}
