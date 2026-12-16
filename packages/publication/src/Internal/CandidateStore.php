<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use FlexCMS\Publication\Data\PublicationCandidate;

/**
 * Ephemeral server-side store for prepared PublicationCandidates bound to session/scope/TTL (04-publication.md).
 * Safe to lose (loss before Publish simply requires re-running PreparePublication; replay of already-committed
 * commands reads permanent pub_generations receipt BEFORE consulting this store).
 */
final class CandidateStore
{
    /** @var array<string, PublicationCandidate> */
    private array $candidates = [];

    public function put(PublicationCandidate $candidate): void
    {
        $this->candidates[$candidate->candidateId] = $candidate;
    }

    public function get(string $candidateId): ?PublicationCandidate
    {
        return $this->candidates[$candidateId] ?? null;
    }

    public function forget(string $candidateId): void
    {
        unset($this->candidates[$candidateId]);
    }

    public function clearSession(string $sessionId): void
    {
        foreach ($this->candidates as $id => $candidate) {
            if ($candidate->sessionId === $sessionId) {
                unset($this->candidates[$id]);
            }
        }
    }

    public function clearAll(): void
    {
        $this->candidates = [];
    }
}
