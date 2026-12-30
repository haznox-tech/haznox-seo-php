<?php

/**
 * Dependency-free tests: php tests/run.php
 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Haznox\\Seo\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use Haznox\Seo\Handler;
use Haznox\Seo\PdoStore;
use Haznox\Seo\Sanitizer;
use Haznox\Seo\Seo;
use Haznox\Seo\Signature;

$failures = 0;
$count = 0;
function check(string $name, bool $ok): void
{
    global $failures, $count;
    $count++;
    if (!$ok) {
        $failures++;
    }
    fwrite(STDOUT, ($ok ? 'PASS  ' : 'FAIL  ') . $name . "\n");
}

check('pinned cross-language vector', Signature::compute('test-secret', '1767225600', 'n0nce', 'PATCH', '/api/haznox/v1/pages/home?x=1', '{"a":1}')
    === 'sha256=e9be469d78cb717460f355ede8edb73d333c09b3786876c2e91b5f82cab4d891');
check('canonical string', Signature::canonical('1767225600', 'n0nce', 'PATCH', '/api/haznox/v1/pages/home?x=1', '{"a":1}')
    === '1767225600.n0nce.PATCH./api/haznox/v1/pages/home?x=1.015abd7f5cc57a2dd94b7590f04ad8084273905ee33ec5cebeae62276a97f862');

$dirty = '<p onclick="x()">Hi <a href="javascript:alert(1)">x</a> <a href="/ok">y</a></p><script>alert(1)</script><style>p{}</style><iframe src=x></iframe><h2>Title</h2>';
check('sanitizer allow-list', Sanitizer::html($dirty) === '<p>Hi <a>x</a> <a href="/ok">y</a></p><h2>Title</h2>');
check('sanitizer entity-encoded scheme', Sanitizer::html('<img src="x" onerror="alert(1)"><a href=" jav&#x61;script:x">z</a>') === '<img src="x"><a>z</a>');
check('sanitizer unicode', Sanitizer::html('<p>தமிழ் हिंदी</p>') === '<p>தமிழ் हिंदी</p>');

$secret = str_repeat('s', 40);
$store = new PdoStore(new PDO('sqlite::memory:'));
$store->migrate();
Handler::upsertPage($store, ['id' => 'services', 'path' => '/services', 'fields' => ['title' => 'Services', 'description' => 'Old', 'h1' => 'Services', 'images' => [['id' => 'hero', 'src' => '/h.jpg', 'alt' => '']]], 'locked_fields' => ['h1']]);
$handler = new Handler($store, ['site_url' => 'https://example.com', 'site_id' => 'hs_test', 'secret' => $secret]);

/** @return array{0: int, 1: array<string, mixed>} */
function call(Handler $handler, string $method, string $path, mixed $body = null, array $extra = [], ?string $secret = null): array
{
    $raw = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES);
    $target = '/api/haznox/v1' . $path;
    $headers = Signature::sign($secret ?? str_repeat('s', 40), $method, $target, $raw) + $extra;
    $response = $handler->handle($method, $target, $headers, $raw);
    return [$response->status, json_decode($response->body, true)];
}

$manifest = json_decode($handler->handle('GET', '/.well-known/haznox-connect.json', [], '')->body, true);
check('manifest public', $manifest['hcp'] === 1 && $manifest['site_id'] === 'hs_test');
check('unsigned refused', $handler->handle('GET', '/api/haznox/v1/health', [], '')->status === 401);
check('wrong secret refused', call($handler, 'GET', '/health', null, [], 'wrong')[0] === 401);
$headers = Signature::sign($secret, 'GET', '/api/haznox/v1/health', '');
check('signed health', $handler->handle('GET', '/api/haznox/v1/health', $headers, '')->status === 200);
$replay = $handler->handle('GET', '/api/haznox/v1/health', $headers, '');
check('replay refused', $replay->status === 401 && json_decode($replay->body, true)['code'] === 'replayed');

[$status, $found] = call($handler, 'GET', '/pages?url=%2Fservices');
$page = $found['items'][0];
check('read by url', $status === 200 && $page['url'] === 'https://example.com/services');
[$status, $body] = call($handler, 'PATCH', '/pages/services', ['base_revision' => 'nope', 'fields' => ['title' => 'X']], ['idempotency-key' => 'k0']);
check('409 stale', $status === 409 && $body['revision'] === $page['revision']);
check('423 locked', call($handler, 'PATCH', '/pages/services', ['base_revision' => $page['revision'], 'fields' => ['h1' => 'X']], ['idempotency-key' => 'k1'])[0] === 423);
check('400 no idempotency key', call($handler, 'PATCH', '/pages/services', ['base_revision' => $page['revision'], 'fields' => ['title' => 'X']])[0] === 400);
$write = ['base_revision' => $page['revision'], 'fields' => ['description' => 'New <b>desc</b>', 'content' => '<p>Hi</p><script>x</script>', 'schema' => [['@type' => 'Dentist']]], 'image_alts' => ['hero' => 'A smiling patient']];
[$status, $written] = call($handler, 'PATCH', '/pages/services', $write, ['idempotency-key' => 'k2']);
check('write', $status === 200 && $written['revision'] !== $page['revision'] && $written['page']['fields']['description'] === 'New desc'
    && $written['page']['fields']['content'] === '<p>Hi</p>' && $written['page']['fields']['images'][0]['alt'] === 'A smiling patient');
[, $replayed] = call($handler, 'PATCH', '/pages/services', $write, ['idempotency-key' => 'k2']);
check('idempotent replay', $replayed['replayed'] === true && $replayed['revision'] === $written['revision']);
check('operation lookup', call($handler, 'GET', '/operations/k2?page_id=services')[1] === ['found' => true, 'revision' => $written['revision']]);
[$status, $restored] = call($handler, 'POST', '/pages/services/restore', ['expected_revision' => $written['revision'], 'fields' => ['description' => 'Old', 'content' => '', 'schema' => []], 'image_alts' => ['hero' => '']], ['idempotency-key' => 'k3']);
check('restore', $status === 200 && $restored['page']['fields']['description'] === 'Old');
check('revisions listed without fields', count(call($handler, 'GET', '/pages/services/revisions')[1]['items']) === 3);
$raw = $handler->handle('GET', '/api/haznox/v1/pages/services', Signature::sign($secret, 'GET', '/api/haznox/v1/pages/services', ''), '')->body;
check('empty facts encode as an object', str_contains($raw, '"facts":{}'));

$next = str_repeat('n', 40);
check('rotate', call($handler, 'POST', '/rotate', ['secret' => $next])[0] === 200);
check('new secret works', call($handler, 'GET', '/health', null, [], $next)[0] === 200);
check('previous secret in grace', call($handler, 'GET', '/health', null, [], $secret)[0] === 200);
$takeover = call($handler, 'POST', '/rotate', ['secret' => str_repeat('x', 40)], [], $secret);
check('rotated-out secret cannot rotate', $takeover[0] === 403 && $takeover[1]['code'] === 'stale_secret');
check('takeover secret refused', call($handler, 'GET', '/health', null, [], str_repeat('x', 40))[0] === 401);
$fresh = str_repeat('f', 40);
$revoked = new Handler($store, ['site_url' => 'https://example.com', 'site_id' => 'hs_test', 'secret' => $fresh]);
check('changed env secret revokes rotated secret', call($revoked, 'GET', '/health', null, [], $next)[0] === 401
    && call($revoked, 'GET', '/health', null, [], $secret)[0] === 401 && call($revoked, 'GET', '/health', null, [], $fresh)[0] === 200);
$cleared = new Handler($store, ['site_url' => 'https://example.com', 'site_id' => 'hs_test', 'secret' => '']);
check('cleared env secret does not keep a rotated secret alive', call($cleared, 'GET', '/health', null, [], $next)[0] === 401
    && call($cleared, 'GET', '/health', null, [], $secret)[0] === 401);
$rotated = str_repeat('r', 40);
$legacyState = ['secret' => $rotated, 'previous' => $fresh, 'previous_until' => 0]; // as written by 1.0.0
$store->setSecretState($legacyState);
check('1.0.0 state kept, not the env secret it replaced', call($revoked, 'GET', '/health', null, [], $fresh)[0] === 401
    && call($revoked, 'GET', '/health', null, [], $rotated)[0] === 200);
check('1.0.0 state never written on read', $store->getSecretState() === $legacyState);
check('cleared env secret fails closed on a 1.0.0 state', call($cleared, 'GET', '/health', null, [], $rotated)[0] === 401);
$other = str_repeat('o', 40);
$changed = new Handler($store, ['site_url' => 'https://example.com', 'site_id' => 'hs_test', 'secret' => $other]);
check('1.0.0 state with an unlinked env secret refuses both', call($changed, 'GET', '/health', null, [], $rotated)[0] === 401
    && call($changed, 'GET', '/health', null, [], $other)[0] === 401);
$store->setSecretState(['secret' => $other, 'configured_fingerprint' => Signature::fingerprint($other)]);
$weakStore = new PdoStore(new PDO('sqlite::memory:'));
$weakStore->migrate();
$weak = new Handler($weakStore, ['site_url' => 'https://example.com', 'site_id' => 'hs_test', 'secret' => 'short']);
check('short secret never signs in', call($weak, 'GET', '/health', null, [], 'short')[0] === 401);
$tricky = true;
foreach (['<<svg onload=x', '&lt;&lt;img src=x onerror=alert(1)', '<<<script>x', '&lt;<&lt;svg/onload=x'] as $input) {
    $tricky = $tricky && !preg_match('/<[a-zA-Z!\/?]/', Sanitizer::text($input));
}
check('repeated < never opens a tag', $tricky);
$metaOnly = new Handler($store, ['site_url' => 'https://example.com', 'site_id' => 'hs_test', 'secret' => $other, 'capabilities' => ['meta']]);
$rev = call($metaOnly, 'GET', '/pages/services', null, [], $other)[1]['revision'];
$blocked = true;
foreach ([['intro' => 'x'], ['faq' => []], ['cta' => 'x'], ['internal_links' => []]] as $i => $f) {
    $blocked = $blocked && call($metaOnly, 'PATCH', '/pages/services', ['base_revision' => $rev, 'fields' => $f], ['idempotency-key' => "cap$i"], $other)[0] === 403;
}
check('every field needs its capability', $blocked
    && call($metaOnly, 'PATCH', '/pages/services', ['base_revision' => $rev, 'fields' => [], 'image_alts' => ['hero' => 'x']], ['idempotency-key' => 'capalt'], $other)[0] === 403);
check('text strips encoded markup', Sanitizer::text('&lt;script&gt;alert(1)&lt;/script&gt;') === 'alert(1)'
    && Sanitizer::text('&lt;img src=x onerror=alert(1)&gt;Hi') === 'Hi' && Sanitizer::text('<b>Tom &amp; Jerry</b> cost < 500') === 'Tom & Jerry cost < 500');

$p = $store->getPageByPath('/services');
$p['fields']['schema'] = [['@type' => 'Dentist', 'name' => '</script><x>']];
check('json-ld cannot close script', !str_contains(Seo::jsonLd($p), '</script><x>'));

fwrite(STDOUT, "\n" . ($count - $failures) . '/' . $count . " passed\n");
exit($failures === 0 ? 0 : 1);
