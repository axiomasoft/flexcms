<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

use DateTimeImmutable;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Editing\SharedSections;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Render\Data\BlockRegistry;

/**
 * Resolves an opaque preview click marker into a server-verified FieldTarget.
 *
 * Re-verifies on every click:
 * - Current ExecutionContext, authentication, and live role permissions (never trusts message payload).
 * - PreviewTicket existence, same session, same principal, same subjectVersion, same site/epoch, non-expired.
 * - Live draft version, schemaHash, and releaseId match (stale previews require a new IssuePreview).
 * - Opaque marker exists in this ticket's server map (previous-revision / forged markers are rejected).
 */
final class ResolveSelection
{
    public function __construct(
        private readonly PreviewTicketStore $tickets,
        private readonly DocumentRows $rows,
        private readonly BlockRegistry $registry,
        private readonly ContentAuthorizer $authorizer = new ContentAuthorizer,
    ) {}

    public function handle(
        ExecutionContext $scope,
        Principal $viewer,
        PreviewSelection $selection,
    ): FieldTarget {
        // 1. Verify principal & preview right BEFORE inspecting marker payload.
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'preview');

        // 2. Verify ticket exists and matches ExecutionContext + session + subject + epoch + expiry + origin.
        $record = $this->tickets->get($selection->ticketToken);
        if ($record === null) {
            throw new ContentException('hidden', 404, 'Preview ticket not found.');
        }

        if (
            $record['installationId'] !== $scope->installationId
            || $record['siteId'] !== $scope->scope->scopeId
        ) {
            throw new ContentException('hidden', 404, 'Preview ticket belongs to another site.');
        }

        $principalVersion = property_exists($principal, 'version') && is_int($principal->version) ? $principal->version : 1;
        if (
            $record['sessionId'] !== $selection->sessionId
            || $record['subjectId'] !== $principal->principalId()
            || $record['subjectVersion'] !== $principalVersion
        ) {
            throw new ContentException('forbidden', 403, 'Preview selection session or principal mismatch.');
        }

        if ($record['allowedOrigin'] !== null && $selection->origin !== $record['allowedOrigin']) {
            throw new ContentException('forbidden', 403, 'Preview postMessage origin mismatch.');
        }

        if ($record['restoreEpoch'] !== $scope->restoreEpoch) {
            throw new ContentException('preview_stale', 409, 'Site scope changed since preview was issued.');
        }

        $expiresAt = $record['expiresAt'] instanceof DateTimeImmutable
            ? $record['expiresAt']
            : new DateTimeImmutable((string) $record['expiresAt']);
        if ($this->tickets->now() >= $expiresAt) {
            throw new ContentException('preview_expired', 403, 'Preview ticket has expired.');
        }

        // 3. Re-verify live draft version, releaseId, and schemaHash.
        $docKey = new DocumentKey($scope, (string) $record['nodeId'], (string) $record['locale']);
        $liveDraft = $this->rows->readDraft($scope, $docKey);
        if (! $liveDraft instanceof DraftDocument || $liveDraft->version !== $record['draftVersion']) {
            throw new ContentException('preview_stale', 409, 'Draft changed; re-open preview before selecting.');
        }

        if ($record['releaseId'] !== $this->registry->releaseId || $record['schemaHash'] !== $this->registry->checksum) {
            throw new ContentException('preview_stale', 409, 'Schema or release changed; re-open preview.');
        }

        if (isset($record['sectionVersions'])) {
            $sections = (new SharedSections($this->rows, $this->authorizer))
                ->all($scope, $viewer, (string) $record['locale']);
            $versions = array_map(static fn (array $section): string => $section['version'], $sections);
            $draftVersions = [];
            foreach (array_keys($sections) as $id) {
                $draftVersions[$id] = $this->rows->readDraft($scope, new DocumentKey($scope, $id, (string) $record['locale']))?->version;
            }
            if ($versions !== $record['sectionVersions'] || $draftVersions !== $record['sectionDraftVersions']) {
                throw new ContentException('preview_stale', 409, 'Shared section changed; re-open preview.');
            }
        }

        // 4. Explicit unbound / ambiguous DOM signals return an explicit unmatched target (open list, zero guess).
        if (str_starts_with($selection->marker, 'unbound:')) {
            return FieldTarget::unmatched(substr($selection->marker, strlen('unbound:')));
        }

        /** @var array<string, array<string, mixed>> $markers */
        $markers = is_array($record['markers'] ?? null) ? $record['markers'] : [];
        $entry = $markers[$selection->marker] ?? null;
        if ($entry === null) {
            throw new ContentException(
                'stale_selection',
                409,
                'Preview marker does not match current preview ticket or revision.',
                [['field' => 'marker', 'code' => 'stale_selection']],
            );
        }

        // If selection includes an explicit itemKey, verify it matches server map.
        if ($selection->itemKey !== null && $entry['itemKey'] !== $selection->itemKey) {
            throw new ContentException(
                'stale_selection',
                409,
                'Item key mismatch for preview marker.',
                [['field' => 'itemKey', 'code' => 'stale_selection']],
            );
        }

        $fieldId = (string) $entry['fieldId'];
        $locked = (bool) ($entry['locked'] ?? false);
        $canWrite = ! $locked && $this->authorizer->can($scope, $viewer, 'write', (string) $entry['nodeId'], $fieldId);

        return new FieldTarget(
            matched: true,
            siteId: (string) $entry['siteId'],
            nodeId: (string) $entry['nodeId'],
            draftVersion: (int) $entry['draftVersion'],
            revision: (string) $entry['revision'],
            instanceChain: array_values((array) $entry['instanceChain']),
            instance: (string) $entry['instance'],
            slot: (string) $entry['slot'],
            definition: (string) $entry['definition'],
            fieldId: $fieldId,
            layer: (string) $entry['layer'],
            itemKey: isset($entry['itemKey']) && is_string($entry['itemKey']) ? $entry['itemKey'] : null,
            editable: $canWrite,
            locked: $locked,
            sourceLink: isset($entry['sourceLink']) && is_string($entry['sourceLink']) ? $entry['sourceLink'] : null,
            reason: null,
        );
    }

    /**
     * Pre-validates ticket existence, site, session, principal, origin, expiry, and live draft version
     * BEFORE HTTP payload field validation runs on selection endpoints.
     */
    public function assertTicketValid(
        ExecutionContext $scope,
        Principal $viewer,
        string $ticketToken,
        string $sessionId,
        ?string $origin = null,
    ): void {
        $principal = $this->authorizer->assertAllowed($scope, $viewer, 'preview');
        $record = $this->tickets->get($ticketToken);
        if ($record === null) {
            throw new ContentException('hidden', 404, 'Preview ticket not found.');
        }
        if ($record['installationId'] !== $scope->installationId || $record['siteId'] !== $scope->scope->scopeId) {
            throw new ContentException('hidden', 404, 'Preview ticket belongs to another site.');
        }
        $principalVersion = property_exists($principal, 'version') && is_int($principal->version) ? $principal->version : 1;
        if (
            $record['sessionId'] !== $sessionId
            || $record['subjectId'] !== $principal->principalId()
            || $record['subjectVersion'] !== $principalVersion
        ) {
            throw new ContentException('forbidden', 403, 'Preview selection session or principal mismatch.');
        }
        if ($record['allowedOrigin'] !== null && $origin !== $record['allowedOrigin']) {
            throw new ContentException('forbidden', 403, 'Preview postMessage origin mismatch.');
        }
        if ($record['restoreEpoch'] !== $scope->restoreEpoch) {
            throw new ContentException('preview_stale', 409, 'Site scope changed since preview was issued.');
        }
        $expiresAt = $record['expiresAt'] instanceof DateTimeImmutable
            ? $record['expiresAt']
            : new DateTimeImmutable((string) $record['expiresAt']);
        if ($this->tickets->now() >= $expiresAt) {
            throw new ContentException('preview_expired', 403, 'Preview ticket has expired.');
        }
    }
}
