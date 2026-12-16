<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

use DateTimeImmutable;

/**
 * Short-lived single-session preview ticket returned to Filament panel by IssuePreview.
 * Server-side marker mappings remain in PreviewTicketStore; the client only receives opaque tokens.
 */
final readonly class PreviewTicket
{
    /**
     * @param array<string, string> $headers
     * @param list<string> $opaqueMarkers Opaque preview-only markers emitted in the authorized preview HTML
     */
    public function __construct(
        public string $token,
        public string $nodeId,
        public string $locale,
        public int $draftVersion,
        public string $releaseId,
        public string $schemaHash,
        public DateTimeImmutable $expiresAt,
        public string $previewUrl,
        public string $html,
        public array $headers,
        public array $opaqueMarkers = [],
        public ?string $selectedLayerTrace = null,
    ) {}
}
