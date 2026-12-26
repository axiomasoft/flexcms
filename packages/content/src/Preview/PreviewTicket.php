<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

use DateTimeImmutable;
use Livewire\Wireable;

/**
 * Short-lived single-session preview ticket returned to Filament panel by IssuePreview.
 * Server-side marker mappings remain in PreviewTicketStore; the client only receives opaque tokens.
 */
final readonly class PreviewTicket implements Wireable
{
    /**
     * @param  array<string, string>  $headers
     * @param  list<string>  $opaqueMarkers  Opaque preview-only markers emitted in the authorized preview HTML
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

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'token' => $this->token,
            'nodeId' => $this->nodeId,
            'locale' => $this->locale,
            'draftVersion' => $this->draftVersion,
            'releaseId' => $this->releaseId,
            'schemaHash' => $this->schemaHash,
            'expiresAt' => $this->expiresAt->format(DATE_ATOM),
            'previewUrl' => $this->previewUrl,
            'html' => $this->html,
            'headers' => $this->headers,
            'opaqueMarkers' => $this->opaqueMarkers,
            'selectedLayerTrace' => $this->selectedLayerTrace,
        ];
    }

    /** @param mixed $value */
    public static function fromLivewire($value): self
    {
        $value = is_array($value) ? $value : [];
        /** @var array<string, string> $headers */
        $headers = is_array($value['headers'] ?? null) ? $value['headers'] : [];

        return new self(
            token: (string) ($value['token'] ?? ''),
            nodeId: (string) ($value['nodeId'] ?? ''),
            locale: (string) ($value['locale'] ?? 'ru'),
            draftVersion: (int) ($value['draftVersion'] ?? 0),
            releaseId: (string) ($value['releaseId'] ?? ''),
            schemaHash: (string) ($value['schemaHash'] ?? ''),
            expiresAt: new DateTimeImmutable((string) ($value['expiresAt'] ?? 'now')),
            previewUrl: (string) ($value['previewUrl'] ?? ''),
            html: (string) ($value['html'] ?? ''),
            headers: $headers,
            opaqueMarkers: is_array($value['opaqueMarkers'] ?? null) ? array_values($value['opaqueMarkers']) : [],
            selectedLayerTrace: isset($value['selectedLayerTrace']) && is_string($value['selectedLayerTrace']) ? $value['selectedLayerTrace'] : null,
        );
    }
}
