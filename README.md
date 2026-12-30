# haznox/seo-php

Let Haznox SEO AI safely improve the pages of a PHP or Laravel site. It
implements the Haznox Connect Protocol (HCP v1):
- Every request from Haznox is HMAC-signed and replay-protected.
- Writes are checked against the revision Haznox read.
- Locked fields are never touched.
- HTML is sanitized.
- Every change can be undone from Haznox.

Requires PHP 8.1+ with ext-dom and ext-pdo (SQLite, MySQL/MariaDB or PostgreSQL).

## Install

```bash
composer require haznox/seo-php
```

On Laravel the service provider is discovered automatically.

### Without Composer

On shared hosting without Composer, download
https://media.haznox.in/downloads/haznox-seo-php.zip, unzip it into your site
and load it once, before any page code:

```php
require __DIR__ . '/haznox-seo-php/autoload.php';
```

Then register `Haznox\Seo\Laravel\HaznoxServiceProvider` in
`bootstrap/providers.php` yourself — without Composer it is not discovered
automatically.

## 1. Pair

1. In Haznox, open **SEO → Autopilot → Connect custom site → Get pairing code**.
2. From your site's folder, run:

   ```bash
   php vendor/haznox/seo-php/bin/pair.php --code HZX-XXXX-XXXX-XXXX-XXXX --site https://www.example.com
   ```

   Installed from the ZIP instead? The path is `haznox-seo-php/bin/pair.php`.

   No shell access? Call `Haznox\Seo\Client::pair($code, $siteUrl)` once from a
   throwaway script instead, then delete the script.

3. It prints `HAZNOX_SITE_URL`, `HAZNOX_SITE_ID`, `HAZNOX_SITE_SECRET` and
   `HAZNOX_WEBHOOK_URL`. Put them in your hosting's environment, or in a config
   file you keep out of version control.

Never commit the secret.

## 2a. Plain PHP

See `examples/php-site/index.php`:

```php
$store = new Haznox\Seo\PdoStore($pdo);
$store->migrate();                       // once
$handler = new Haznox\Seo\Handler($store, ['stack' => 'php']);
if ($response = $handler->handleGlobals()) { $response->emit(); exit; }

$page = $store->getPageByPath($path);
echo Haznox\Seo\Seo::headTags($page);    // title, description, canonical, og, JSON-LD
echo $page['fields']['content'];         // sanitized on every write
```

## 2b. Laravel

The service provider auto-registers. It does three things:
- binds `PdoStore` on the default DB connection;
- serves `/.well-known/haznox-connect.json` and `/api/haznox/v1/{path}`;
- keeps both routes outside the `web` group, so no CSRF or session applies.

Create the tables once with `app(Haznox\Seo\StoreInterface::class)->migrate()`.

## 3. Seed pages and lock fields

```php
Haznox\Seo\Handler::upsertPage($store, [
    'id' => 'teeth-whitening', 'path' => '/services/teeth-whitening',
    'fields' => ['title' => '...', 'h1' => '...'], 'locked_fields' => ['h1'],
]);
```

## 4. Tell Haznox about your own edits

```php
Haznox\Seo\Client::sendEvent(['event' => 'page.updated', 'url' => '/services/teeth-whitening']);
Haznox\Seo\Client::sendEvent(['event' => 'deploy.completed']);
```

## Revoking access

To revoke access (for example if the secret leaked): pair again for a new
secret and put it in `HAZNOX_SITE_SECRET`. Changing that value discards every
secret rotated in before it.

Upgrading from 1.0.0 after Haznox rotated your secret: if your site then
refuses Haznox, clear the stored secret
(`DELETE FROM haznox_settings WHERE name = 'secret'`, with your table prefix)
and pair again.

## Test and check

```bash
composer test     # or: php tests/run.php
```

Haznox also runs a conformance check against a live site, which writes one field
of a page and then restores it. Ask support to run it once you are paired.
