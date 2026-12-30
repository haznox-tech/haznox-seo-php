<?php

/**
 * Pair this site with Haznox SEO AI from the command line:
 *
 *   php haznox-seo-php/bin/pair.php --code HZX-XXXX-XXXX-XXXX-XXXX --site https://www.example.com
 *
 * Prints the HAZNOX_* values to add to your hosting's environment (or to a
 * config file kept out of version control). Never commit the secret.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/autoload.php';

$options = getopt('', ['code:', 'site:', 'api:', 'base-path:', 'stack:']);
$code = is_string($options['code'] ?? null) ? $options['code'] : (getenv('HAZNOX_PAIRING_CODE') ?: '');
$site = is_string($options['site'] ?? null) ? $options['site'] : (getenv('HAZNOX_SITE_URL') ?: '');
if ($code === '' || $site === '') {
    fwrite(STDERR, "usage: php bin/pair.php --code <pairing code> --site <https://your-site> [--api <url>] [--base-path /api/haznox/v1] [--stack php]\n");
    exit(2);
}

try {
    $pair = Haznox\Seo\Client::pair(
        $code,
        $site,
        is_string($options['api'] ?? null) ? $options['api'] : null,
        is_string($options['base-path'] ?? null) ? $options['base-path'] : '/api/haznox/v1',
        is_string($options['stack'] ?? null) ? $options['stack'] : 'php',
    );
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}

echo 'HAZNOX_SITE_URL=' . $site . "\n";
echo 'HAZNOX_SITE_ID=' . $pair['site_id'] . "\n";
echo 'HAZNOX_SITE_SECRET=' . $pair['secret'] . "\n";
echo 'HAZNOX_WEBHOOK_URL=' . $pair['webhook_url'] . "\n";
