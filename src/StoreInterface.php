<?php

declare(strict_types=1);

namespace Haznox\Seo;

/**
 * Where pages, revisions, operations and nonces live. A page is an array:
 * {id, path, type, lang, status, revision, updated_at, fields, locked_fields}.
 */
interface StoreInterface
{
    /** @return list<array<string, mixed>> */
    public function listPages(): array;

    /** @return array<string, mixed>|null */
    public function getPage(string $id): ?array;

    /** @return array<string, mixed>|null */
    public function getPageByPath(string $path): ?array;

    /**
     * Compare-and-set: save only if the stored revision still equals
     * $expectedRevision (null = the page must not exist yet).
     *
     * @param array<string, mixed> $page
     * @param array<string, mixed> $entry revision entry {revision, created_at, reason, proposal_id, fields}
     */
    public function savePage(array $page, ?string $expectedRevision, array $entry): bool;

    /** @return list<array<string, mixed>> newest first */
    public function revisions(string $id): array;

    /** @return array{page_id: string, revision: string, response: array<string, mixed>}|null */
    public function getOperation(string $key): ?array;

    /** @param array{page_id: string, revision: string, response: array<string, mixed>} $record */
    public function saveOperation(string $key, array $record): void;

    /** Record a nonce atomically; false when already seen inside the window. */
    public function useNonce(string $nonce, int $now, int $ttl): bool;

    /** @return array{secret: string, previous?: string, previous_until?: int, configured_fingerprint?: string}|null */
    public function getSecretState(): ?array;

    /** @param array{secret: string, previous?: string, previous_until?: int, configured_fingerprint?: string} $state */
    public function setSecretState(array $state): void;

    /** @return list<array{from: string, to: string, status: int}> */
    public function listRedirects(): array;

    /** @param list<array{from: string, to: string, status: int}> $redirects */
    public function saveRedirects(array $redirects): void;

    public function record404(string $path): void;

    /** @return list<array{path: string, hits: int, last_seen: string}> */
    public function list404(): array;
}
