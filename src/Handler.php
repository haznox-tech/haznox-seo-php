<?php

declare(strict_types=1);

namespace Haznox\Seo;

use InvalidArgumentException;
use Throwable;

/**
 * The HCP v1 server, framework-agnostic: handle(method, target, headers, body).
 * Behaviour mirrors backend/app/services/seo/hcp/reference_site.py and the
 * Node SDK, checked by backend/scripts/hcp_conformance.py.
 */
final class Handler
{
    public const SDK = 'haznox/seo-php';
    public const VERSION = '1.0.3';
    public const WELL_KNOWN = '/.well-known/haznox-connect.json';
    public const FIELDS = ['title', 'description', 'robots', 'canonical', 'og_image', 'h1', 'intro', 'content', 'sections', 'faq', 'facts', 'cta', 'schema', 'internal_links'];
    public const CAPABILITIES = ['meta', 'h1', 'content', 'schema', 'media', 'redirects', '404_log', 'revalidate'];
    private const META = ['title', 'description', 'canonical', 'robots', 'og_image'];
    private const PREVIOUS_SECRET_SECONDS = 86400;

    private readonly string $basePath;
    private readonly string $siteUrl;
    private readonly string $siteId;
    private readonly string $secret;
    /** @var list<string> */
    private readonly array $capabilities;
    /** @var (callable(list<string>): void)|null */
    private $revalidate;

    /**
     * @param array{site_url?: string, site_id?: string, secret?: string, base_path?: string, stack?: string,
     *              languages?: list<string>, page_types?: list<string>, capabilities?: list<string>,
     *              max_body_kb?: int, revalidate?: callable(list<string>): void} $options
     */
    public function __construct(private readonly StoreInterface $store, private readonly array $options = [])
    {
        $this->basePath = '/' . trim($options['base_path'] ?? '/api/haznox/v1', '/');
        $this->siteUrl = rtrim($options['site_url'] ?? (string) getenv('HAZNOX_SITE_URL'), '/');
        $this->siteId = $options['site_id'] ?? (string) getenv('HAZNOX_SITE_ID');
        $this->secret = $options['secret'] ?? (string) getenv('HAZNOX_SITE_SECRET');
        $this->capabilities = $options['capabilities'] ?? self::CAPABILITIES;
        $this->revalidate = $options['revalidate'] ?? null;
    }

    public function isHaznoxPath(string $path): bool
    {
        return $path === self::WELL_KNOWN || str_starts_with($path, $this->basePath . '/');
    }

    /** Handle the current plain-PHP request. Returns null when the path is not an HCP route. */
    public function handleGlobals(): ?Response
    {
        $target = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        if (!$this->isHaznoxPath((string) parse_url($target, PHP_URL_PATH))) {
            return null;
        }
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string) $key, 5)))] = (string) $value;
            }
        }
        return $this->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $target, $headers, (string) file_get_contents('php://input'));
    }

    /** @param array<string, string> $headers */
    public function handle(string $method, string $target, array $headers, string $body): Response
    {
        $method = strtoupper($method);
        $headers = array_change_key_case($headers, CASE_LOWER);
        $path = (string) parse_url($target, PHP_URL_PATH);
        if ($path === self::WELL_KNOWN && $method === 'GET') {
            return Response::json(200, $this->manifest());
        }
        if (!str_starts_with($path, $this->basePath . '/')) {
            return $this->fail(404, 'not_found', 'No such route.');
        }
        if (strlen($body) > ($this->options['max_body_kb'] ?? 512) * 1024) {
            return $this->fail(413, 'too_large', 'Request body is too large.');
        }
        $verdict = Signature::verify($this->secrets(), $headers, $method, $target, $body);
        if (!$verdict['ok']) {
            return $this->fail(401, (string) $verdict['reason'], 'Request signature refused.');
        }
        if (!$this->store->useNonce((string) $verdict['nonce'], time(), Signature::NONCE_TTL)) {
            return $this->fail(401, 'replayed', 'Nonce already used.');
        }
        $payload = [];
        if ($body !== '') {
            $payload = json_decode($body, true);
            if (!is_array($payload) || (array_is_list($payload) && $payload !== [])) {
                return $this->fail(400, 'bad_request', 'Body must be a JSON object.');
            }
        }
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
        $parts = array_values(array_map('rawurldecode', array_filter(explode('/', substr($path, strlen($this->basePath))), 'strlen')));
        try {
            return $this->route($method, $parts, $query, $payload, $headers[Signature::IDEMPOTENCY] ?? null, (int) ($verdict['secret_index'] ?? -1));
        } catch (Throwable) {
            return $this->fail(500, 'internal', 'The site failed to handle the request.');
        }
    }

    /**
     * Add or replace a page from your own code (seed, CMS import). Not exposed over HCP.
     *
     * @param array{id: string, path: string, type?: string, lang?: string, status?: string, fields?: array<string, mixed>, locked_fields?: list<string>} $input
     * @return array<string, mixed>
     */
    public static function upsertPage(StoreInterface $store, array $input): array
    {
        $current = $store->getPage($input['id']);
        $page = [
            'id' => $input['id'],
            'path' => $input['path'],
            'type' => $input['type'] ?? 'page',
            'lang' => $input['lang'] ?? 'en',
            'status' => $input['status'] ?? 'published',
            'revision' => bin2hex(random_bytes(8)),
            'updated_at' => gmdate('c'),
            'fields' => array_merge(self::emptyFields(), $current['fields'] ?? [], $input['fields'] ?? []),
            'locked_fields' => $input['locked_fields'] ?? $current['locked_fields'] ?? [],
        ];
        $entry = ['revision' => $page['revision'], 'created_at' => $page['updated_at'], 'reason' => $current ? 'developer' : 'created', 'proposal_id' => null, 'fields' => $page['fields']];
        if (!$store->savePage($page, $current['revision'] ?? null, $entry)) {
            throw new InvalidArgumentException('Page ' . $input['id'] . ' changed while saving; retry.');
        }
        return $page;
    }

    /** @return array<string, mixed> */
    public static function emptyFields(): array
    {
        return [
            'title' => '', 'description' => '', 'robots' => '', 'canonical' => '', 'og_image' => '', 'h1' => '', 'intro' => '',
            'content' => '', 'sections' => [], 'faq' => [], 'facts' => [], 'cta' => '', 'images' => [], 'schema' => [], 'internal_links' => [],
        ];
    }

    /**
     * Secrets that may sign a request, current first. A rotated secret in the
     * store wins, unless the owner has since changed HAZNOX_SITE_SECRET: that is
     * how a compromised site revokes every secret rotated in.
     *
     * @return list<string>
     */
    private function secrets(): array
    {
        $state = $this->store->getSecretState();
        if ($state === null || Signature::stateRevoked($state, $this->secret)) {
            return self::strong([$this->secret]);
        }
        if (!isset($state['configured_fingerprint']) && $this->secret !== '') {
            // 1.0.0 state: adopt it under the current env secret, so changing that secret revokes it from now on.
            $state['configured_fingerprint'] = Signature::fingerprint($this->secret);
            $this->store->setSecretState($state);
        }
        $list = [$state['secret']];
        if (isset($state['previous']) && ($state['previous_until'] ?? 0) > time()) {
            $list[] = $state['previous'];
        }
        return self::strong($list);
    }

    /**
     * Drop secrets too short to be safe; an empty list refuses every signed request.
     *
     * @param list<string> $secrets
     * @return list<string>
     */
    private static function strong(array $secrets): array
    {
        return array_values(array_filter($secrets, static fn (string $secret): bool => strlen($secret) >= Signature::MIN_SECRET_LENGTH));
    }

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        return [
            'hcp' => 1,
            'site_id' => $this->siteId,
            'base_path' => $this->basePath,
            'stack' => $this->options['stack'] ?? 'php',
            'languages' => $this->options['languages'] ?? ['en'],
            'capabilities' => $this->capabilities,
            'page_types' => $this->options['page_types'] ?? ['page', 'service', 'location', 'blog'],
            'max_body_kb' => $this->options['max_body_kb'] ?? 512,
        ];
    }

    /**
     * @param list<string> $parts
     * @param array<string, mixed> $query
     * @param array<string, mixed> $payload
     */
    private function route(string $method, array $parts, array $query, array $payload, ?string $key, int $secretIndex = -1): Response
    {
        [$head, $id, $tail] = array_pad($parts, 3, null);
        if (count($parts) > 3) {
            return $this->fail(404, 'not_found', 'No such route.');
        }
        if ($head === 'health' && $id === null && $method === 'GET') {
            return Response::json(200, ['ok' => true, 'sdk' => self::SDK, 'version' => self::VERSION, 'time' => time()]);
        }
        if ($head === 'pages' && $id === null && $method === 'GET') {
            $pages = $this->store->listPages();
            if (isset($query['url']) && is_string($query['url'])) {
                $wanted = (string) parse_url($query['url'], PHP_URL_PATH) ?: '/';
                $pages = array_values(array_filter($pages, static fn (array $p): bool => $p['path'] === $wanted));
            }
            $limit = min(max((int) ($query['limit'] ?? 100), 1), 500);
            $offset = max((int) ($query['cursor'] ?? 0), 0);
            $items = array_map(fn (array $p): array => $this->publicPage($p), array_slice($pages, $offset, $limit));
            return Response::json(200, ['items' => $items, 'next_cursor' => $offset + $limit < count($pages) ? (string) ($offset + $limit) : null]);
        }
        if ($head === 'operations' && $id !== null && $tail === null && $method === 'GET') {
            $op = $this->store->getOperation($id);
            $found = $op !== null && (!isset($query['page_id']) || $query['page_id'] === '' || $op['page_id'] === $query['page_id']);
            return Response::json(200, ['found' => $found, 'revision' => $found ? $op['revision'] : null]);
        }
        if ($head === 'revalidate' && $id === null && $method === 'POST') {
            $paths = array_values(array_filter(array_map('strval', is_array($payload['paths'] ?? null) ? $payload['paths'] : []), static fn (string $p): bool => str_starts_with($p, '/')));
            $paths = array_slice($paths, 0, 100);
            if ($this->revalidate !== null) {
                ($this->revalidate)($paths);
            }
            return Response::json(200, ['ok' => true, 'paths' => $paths]);
        }
        if ($head === 'rotate' && $id === null && $method === 'POST') {
            // Only the current secret may rotate: a rotated-out secret in its grace period can't install a new one.
            if ($secretIndex !== 0) {
                return $this->fail(403, 'stale_secret', 'Rotate with the current secret.');
            }
            $secret = $payload['secret'] ?? null;
            if (!is_string($secret) || strlen($secret) < 32) {
                return $this->fail(400, 'bad_request', 'secret must be at least 32 characters.');
            }
            $this->store->setSecretState([
                'secret' => $secret,
                'previous' => $this->secrets()[0],
                'previous_until' => time() + self::PREVIOUS_SECRET_SECONDS,
                'configured_fingerprint' => Signature::fingerprint($this->secret),
            ]);
            return Response::json(200, ['ok' => true]);
        }
        if ($head === 'redirects' && $id === null) {
            if (!in_array('redirects', $this->capabilities, true)) {
                return $this->fail(403, 'capability_missing', 'Redirects are not enabled.');
            }
            if ($method === 'GET') {
                return Response::json(200, ['items' => $this->store->listRedirects()]);
            }
            if ($method === 'PUT') {
                $items = $payload['items'] ?? null;
                if (!is_array($items) || count($items) > 5000) {
                    return $this->fail(400, 'bad_request', 'items must be a list (max 5000).');
                }
                $clean = [];
                foreach ($items as $item) {
                    if (!is_array($item) || !is_string($item['from'] ?? null) || !is_string($item['to'] ?? null) || !str_starts_with($item['from'], '/')) {
                        return $this->fail(400, 'bad_request', 'each redirect needs from (a path) and to');
                    }
                    $status = in_array($item['status'] ?? 301, [302, 308], true) ? $item['status'] : 301;
                    $clean[] = ['from' => $item['from'], 'to' => $item['to'], 'status' => $status];
                }
                $this->store->saveRedirects($clean);
                return Response::json(200, ['ok' => true, 'count' => count($clean)]);
            }
        }
        if ($head === '404-log' && $id === null && $method === 'GET') {
            return Response::json(200, ['items' => $this->store->list404()]);
        }
        if ($head === 'pages' && $id !== null) {
            $page = $this->store->getPage($id);
            if ($page === null) {
                return $this->fail(404, 'not_found', 'No such page.');
            }
            if ($tail === null && $method === 'GET') {
                return Response::json(200, $this->publicPage($page));
            }
            if ($tail === 'revisions' && $method === 'GET') {
                $items = array_map(static function (array $entry): array {
                    unset($entry['fields']);
                    return $entry;
                }, $this->store->revisions($id));
                return Response::json(200, ['items' => $items]);
            }
            if ($tail === 'snapshot' && $method === 'POST') {
                return Response::json(200, ['snapshot_id' => $page['id'] . '@' . $page['revision'], 'page' => $this->publicPage($page)]);
            }
            if ($tail === null && $method === 'PATCH') {
                return $this->write($page, $payload, $key, 'base_revision');
            }
            if ($tail === 'restore' && $method === 'POST') {
                return $this->write($page, $payload, $key, 'expected_revision');
            }
        }
        return $this->fail(404, 'not_found', 'No such route.');
    }

    /**
     * @param array<string, mixed> $page
     * @param array<string, mixed> $payload
     */
    private function write(array $page, array $payload, ?string $key, string $baseField): Response
    {
        if ($key === null || $key === '') {
            return $this->fail(400, 'idempotency_key_required', 'Idempotency-Key header is required.');
        }
        $done = $this->store->getOperation($key);
        if ($done !== null) {
            return Response::json(200, array_merge($done['response'], ['replayed' => true]));
        }
        if (($payload[$baseField] ?? null) !== $page['revision']) {
            return $this->fail(409, 'stale_revision', 'The page changed since Haznox read it.', ['revision' => $page['revision']]);
        }
        $fields = $payload['fields'] ?? [];
        $alts = $payload['image_alts'] ?? [];
        if (!is_array($fields) || !is_array($alts) || (array_is_list($fields) && $fields !== []) || (array_is_list($alts) && $alts !== [])) {
            return $this->fail(400, 'bad_request', 'fields and image_alts must be objects.');
        }
        foreach (array_keys($fields) as $name) {
            if (!in_array($name, self::FIELDS, true)) {
                return $this->fail(400, 'unknown_field', 'Unknown field: ' . $name);
            }
        }
        $locked = array_values(array_intersect(array_keys($fields), $page['locked_fields'] ?? []));
        if ($locked !== []) {
            return $this->fail(423, 'locked_field', 'The site owner locked: ' . implode(', ', $locked), ['fields' => $locked]);
        }
        // Every field maps to an advertised capability, so nothing is writable by default.
        $needed = array_map(static fn (string $name): string => in_array($name, self::META, true) ? 'meta' : (in_array($name, ['h1', 'schema'], true) ? $name : 'content'), array_map('strval', array_keys($fields)));
        if ($alts !== []) {
            $needed[] = 'media';
        }
        foreach (array_unique($needed) as $capability) {
            if (!in_array($capability, $this->capabilities, true)) {
                return $this->fail(403, 'capability_missing', "This site doesn't let Haznox change that field.");
            }
        }
        $imageIds = array_column($page['fields']['images'] ?? [], 'id');
        foreach (array_keys($alts) as $imageId) {
            if (!in_array((string) $imageId, $imageIds, true)) {
                return $this->fail(400, 'unknown_image', 'No such image on this page.');
            }
        }
        $next = $page;
        try {
            foreach ($fields as $name => $value) {
                $next['fields'][$name] = $this->clean((string) $name, $value);
            }
        } catch (InvalidArgumentException $error) {
            return $this->fail(400, 'bad_field', $error->getMessage());
        }
        $next['fields']['images'] = array_map(static function (array $img) use ($alts): array {
            if (array_key_exists($img['id'], $alts)) {
                $img['alt'] = Sanitizer::text((string) $alts[$img['id']]);
            }
            return $img;
        }, $page['fields']['images'] ?? []);
        $next['revision'] = bin2hex(random_bytes(8));
        $next['updated_at'] = gmdate('c');
        $reason = is_string($payload['reason'] ?? null) ? substr($payload['reason'], 0, 200) : ($baseField === 'base_revision' ? 'haznox' : 'restore');
        $entry = [
            'revision' => $next['revision'],
            'created_at' => $next['updated_at'],
            'reason' => $reason,
            'proposal_id' => is_string($payload['proposal_id'] ?? null) ? substr($payload['proposal_id'], 0, 100) : null,
            'fields' => $next['fields'],
        ];
        if (!$this->store->savePage($next, $page['revision'], $entry)) {
            $current = $this->store->getPage($page['id']);
            return $this->fail(409, 'stale_revision', 'The page changed while Haznox was writing.', ['revision' => $current['revision'] ?? null]);
        }
        $response = ['revision' => $next['revision'], 'page' => $this->publicPage($next), 'replayed' => false];
        $this->store->saveOperation($key, ['page_id' => $page['id'], 'revision' => $next['revision'], 'response' => $response]);
        return Response::json(200, $response);
    }

    private function clean(string $name, mixed $value): mixed
    {
        if ($name === 'content') {
            return is_string($value) ? Sanitizer::html($value) : '';
        }
        if ($name === 'schema') {
            if (!is_array($value) || !array_is_list($value)) {
                throw new InvalidArgumentException('schema must be an array of JSON-LD objects');
            }
            foreach ($value as $item) {
                if (!is_array($item) || (array_is_list($item) && $item !== [])) {
                    throw new InvalidArgumentException('every schema item must be an object');
                }
            }
            return $value;
        }
        if (in_array($name, ['sections', 'faq', 'internal_links'], true)) {
            if (!is_array($value) || !array_is_list($value)) {
                throw new InvalidArgumentException($name . ' must be an array');
            }
            return array_map(static function (mixed $item) use ($name): array {
                if (!is_array($item)) {
                    throw new InvalidArgumentException($name . ' items must be objects');
                }
                $out = [];
                foreach ($item as $k => $v) {
                    $out[$k] = $k === 'body' ? Sanitizer::html((string) $v) : Sanitizer::text((string) $v);
                }
                return $out;
            }, $value);
        }
        if ($name === 'facts') {
            if (!is_array($value)) {
                throw new InvalidArgumentException('facts must be an object');
            }
            return array_map(static fn (mixed $v): string => Sanitizer::text(is_scalar($v) ? (string) $v : ''), $value);
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException($name . ' must be text');
        }
        return Sanitizer::text($value);
    }

    /**
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    private function publicPage(array $page): array
    {
        $out = $page;
        unset($out['path']);
        $out['url'] = $this->siteUrl . $page['path'];
        $out['fields']['facts'] = (object) ($page['fields']['facts'] ?? []);
        $out['fields']['schema'] = array_map(static fn (array $item): object => (object) $item, $page['fields']['schema'] ?? []);
        return $out;
    }

    /** @param array<string, mixed> $extra */
    private function fail(int $status, string $code, string $message, array $extra = []): Response
    {
        return Response::json($status, array_merge(['code' => $code, 'message' => $message, 'retryable' => $status === 429 || $status >= 500], $extra));
    }
}
