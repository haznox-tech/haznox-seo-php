<?php

declare(strict_types=1);

namespace Haznox\Seo;

use PDO;
use PDOException;

/**
 * StoreInterface over PDO (SQLite, MySQL/MariaDB, PostgreSQL), the B6 tables
 * of HAZNOX_SITE_INTEGRATION.md. Call migrate() once to create them.
 */
final class PdoStore implements StoreInterface
{
    private const KEEP_REVISIONS = 50;

    public function __construct(private readonly PDO $pdo, private readonly string $prefix = 'haznox_')
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function migrate(): void
    {
        $p = $this->prefix;
        $sql = [
            "CREATE TABLE IF NOT EXISTS {$p}pages (id VARCHAR(191) PRIMARY KEY, path VARCHAR(191) NOT NULL UNIQUE, revision VARCHAR(64) NOT NULL, data TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS {$p}page_revisions (page_id VARCHAR(191) NOT NULL, revision VARCHAR(64) NOT NULL, created_at VARCHAR(40) NOT NULL, reason VARCHAR(200) NOT NULL, proposal_id VARCHAR(100), fields TEXT NOT NULL, PRIMARY KEY (page_id, revision))",
            "CREATE TABLE IF NOT EXISTS {$p}operations (op_key VARCHAR(191) PRIMARY KEY, page_id VARCHAR(191) NOT NULL, revision VARCHAR(64) NOT NULL, response TEXT NOT NULL, created_at INTEGER NOT NULL)",
            "CREATE TABLE IF NOT EXISTS {$p}nonces (nonce VARCHAR(128) PRIMARY KEY, seen_at INTEGER NOT NULL)",
            "CREATE TABLE IF NOT EXISTS {$p}settings (name VARCHAR(64) PRIMARY KEY, value TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS {$p}redirects (from_path VARCHAR(191) PRIMARY KEY, to_url TEXT NOT NULL, status INTEGER NOT NULL)",
            "CREATE TABLE IF NOT EXISTS {$p}404_log (path VARCHAR(191) PRIMARY KEY, hits INTEGER NOT NULL, last_seen VARCHAR(40) NOT NULL)",
        ];
        foreach ($sql as $statement) {
            $this->pdo->exec($statement);
        }
    }

    public function listPages(): array
    {
        $rows = $this->pdo->query("SELECT data FROM {$this->prefix}pages ORDER BY path")->fetchAll(PDO::FETCH_COLUMN);
        return array_map(fn (string $data): array => $this->decode($data), $rows);
    }

    public function getPage(string $id): ?array
    {
        return $this->one("SELECT data FROM {$this->prefix}pages WHERE id = ?", [$id]);
    }

    public function getPageByPath(string $path): ?array
    {
        return $this->one("SELECT data FROM {$this->prefix}pages WHERE path = ?", [$path]);
    }

    public function savePage(array $page, ?string $expectedRevision, array $entry): bool
    {
        $p = $this->prefix;
        $this->pdo->beginTransaction();
        try {
            if ($expectedRevision === null) {
                $stmt = $this->pdo->prepare("INSERT INTO {$p}pages (id, path, revision, data) VALUES (?, ?, ?, ?)");
                $stmt->execute([$page['id'], $page['path'], $page['revision'], $this->encode($page)]);
            } else {
                $stmt = $this->pdo->prepare("UPDATE {$p}pages SET path = ?, revision = ?, data = ? WHERE id = ? AND revision = ?");
                $stmt->execute([$page['path'], $page['revision'], $this->encode($page), $page['id'], $expectedRevision]);
                if ($stmt->rowCount() !== 1) {
                    $this->pdo->rollBack();
                    return false;
                }
            }
            $this->pdo->prepare("INSERT INTO {$p}page_revisions (page_id, revision, created_at, reason, proposal_id, fields) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$page['id'], $entry['revision'], $entry['created_at'], $entry['reason'], $entry['proposal_id'], $this->encode($entry['fields'])]);
            $this->pdo->commit();
        } catch (PDOException) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            return false;
        }
        $old = array_slice($this->revisions((string) $page['id']), self::KEEP_REVISIONS);
        $delete = $this->pdo->prepare("DELETE FROM {$p}page_revisions WHERE page_id = ? AND revision = ?");
        foreach ($old as $stale) {
            $delete->execute([$page['id'], $stale['revision']]);
        }
        return true;
    }

    public function revisions(string $id): array
    {
        $stmt = $this->pdo->prepare("SELECT revision, created_at, reason, proposal_id, fields FROM {$this->prefix}page_revisions WHERE page_id = ? ORDER BY created_at DESC, revision DESC");
        $stmt->execute([$id]);
        return array_map(fn (array $row): array => [
            'revision' => $row['revision'],
            'created_at' => $row['created_at'],
            'reason' => $row['reason'],
            'proposal_id' => $row['proposal_id'],
            'fields' => $this->decode($row['fields']),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function getOperation(string $key): ?array
    {
        $stmt = $this->pdo->prepare("SELECT page_id, revision, response FROM {$this->prefix}operations WHERE op_key = ?");
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return ['page_id' => $row['page_id'], 'revision' => $row['revision'], 'response' => $this->decode($row['response'])];
    }

    public function saveOperation(string $key, array $record): void
    {
        try {
            $this->pdo->prepare("INSERT INTO {$this->prefix}operations (op_key, page_id, revision, response, created_at) VALUES (?, ?, ?, ?, ?)")
                ->execute([$key, $record['page_id'], $record['revision'], $this->encode($record['response']), time()]);
        } catch (PDOException) {
            // Same key written concurrently: the first record wins.
        }
    }

    public function useNonce(string $nonce, int $now, int $ttl): bool
    {
        if (random_int(1, 50) === 1) {
            $this->pdo->prepare("DELETE FROM {$this->prefix}nonces WHERE seen_at < ?")->execute([$now - $ttl]);
        }
        $stmt = $this->pdo->prepare("SELECT seen_at FROM {$this->prefix}nonces WHERE nonce = ?");
        $stmt->execute([$nonce]);
        $seen = $stmt->fetchColumn();
        if ($seen !== false) {
            if ((int) $seen >= $now - $ttl) {
                return false;
            }
            $this->pdo->prepare("DELETE FROM {$this->prefix}nonces WHERE nonce = ?")->execute([$nonce]);
        }
        try {
            $this->pdo->prepare("INSERT INTO {$this->prefix}nonces (nonce, seen_at) VALUES (?, ?)")->execute([$nonce, $now]);
            return true;
        } catch (PDOException) {
            return false;
        }
    }

    public function getSecretState(): ?array
    {
        $stmt = $this->pdo->prepare("SELECT value FROM {$this->prefix}settings WHERE name = 'secret'");
        $stmt->execute();
        $value = $stmt->fetchColumn();
        return $value === false ? null : $this->decode((string) $value);
    }

    public function setSecretState(array $state): void
    {
        $this->pdo->beginTransaction();
        $this->pdo->exec("DELETE FROM {$this->prefix}settings WHERE name = 'secret'");
        $this->pdo->prepare("INSERT INTO {$this->prefix}settings (name, value) VALUES ('secret', ?)")->execute([$this->encode($state)]);
        $this->pdo->commit();
    }

    public function listRedirects(): array
    {
        $rows = $this->pdo->query("SELECT from_path, to_url, status FROM {$this->prefix}redirects ORDER BY from_path")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $r): array => ['from' => $r['from_path'], 'to' => $r['to_url'], 'status' => (int) $r['status']], $rows);
    }

    public function saveRedirects(array $redirects): void
    {
        $this->pdo->beginTransaction();
        $this->pdo->exec("DELETE FROM {$this->prefix}redirects");
        $insert = $this->pdo->prepare("INSERT INTO {$this->prefix}redirects (from_path, to_url, status) VALUES (?, ?, ?)");
        foreach ($redirects as $r) {
            $insert->execute([$r['from'], $r['to'], $r['status']]);
        }
        $this->pdo->commit();
    }

    public function record404(string $path): void
    {
        $path = substr($path, 0, 191);
        $now = gmdate('c');
        $update = $this->pdo->prepare("UPDATE {$this->prefix}404_log SET hits = hits + 1, last_seen = ? WHERE path = ?");
        $update->execute([$now, $path]);
        if ($update->rowCount() === 0) {
            try {
                $this->pdo->prepare("INSERT INTO {$this->prefix}404_log (path, hits, last_seen) VALUES (?, 1, ?)")->execute([$path, $now]);
            } catch (PDOException) {
                $update->execute([$now, $path]);
            }
        }
    }

    public function list404(): array
    {
        $rows = $this->pdo->query("SELECT path, hits, last_seen FROM {$this->prefix}404_log ORDER BY hits DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $r): array => ['path' => $r['path'], 'hits' => (int) $r['hits'], 'last_seen' => $r['last_seen']], $rows);
    }

    /** @param list<string> $args */
    private function one(string $sql, array $args): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);
        $data = $stmt->fetchColumn();
        return $data === false ? null : $this->decode((string) $data);
    }

    private function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed> */
    private function decode(string $json): array
    {
        $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        return is_array($value) ? $value : [];
    }
}
