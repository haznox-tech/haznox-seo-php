<?php

/**
 * Reference plain-PHP site for HCP v1, run with the built-in server:
 *
 *   HAZNOX_SITE_SECRET=... php -S localhost:8783 index.php
 *   (Haznox runs the conformance check against this from its side.)
 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Haznox\\Seo\\';
    if (str_starts_with($class, $prefix)) {
        require __DIR__ . '/../../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

use Haznox\Seo\Handler;
use Haznox\Seo\PdoStore;
use Haznox\Seo\Sanitizer;
use Haznox\Seo\Seo;

$siteUrl = getenv('HAZNOX_SITE_URL') ?: 'http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost:8783');
$store = new PdoStore(new PDO('sqlite:' . (getenv('HAZNOX_DB') ?: __DIR__ . '/haznox.sqlite')));
$store->migrate();
if ($store->getPageByPath('/haznox-test') === null) {
    Handler::upsertPage($store, [
        'id' => 'haznox-test',
        'path' => '/haznox-test',
        'fields' => ['title' => 'Test page', 'description' => 'Conformance test page', 'h1' => 'Hello', 'content' => '<p>Test</p>'],
        'locked_fields' => ['h1'],
    ]);
}

$handler = new Handler($store, ['site_url' => $siteUrl, 'site_id' => getenv('HAZNOX_SITE_ID') ?: 'hs_php_example']);
$response = $handler->handleGlobals();
if ($response !== null) {
    $response->emit();
    return;
}

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$page = $store->getPageByPath($path);
if ($page === null || $page['status'] !== 'published') {
    $store->record404($path);
    http_response_code(404);
    echo 'Not found';
    return;
}
?>
<!doctype html>
<html lang="<?= Sanitizer::escape($page['lang']) ?>">
<head>
<?= Seo::headTags($page, $siteUrl) ?>
</head>
<body>
<h1><?= Sanitizer::escape($page['fields']['h1']) ?></h1>
<?= $page['fields']['content'] /* sanitized on every write */ ?>
</body>
</html>
