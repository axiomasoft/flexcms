<?php

declare(strict_types=1);

namespace Chatom\Search\Data;

use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Search\Enums\ProjectionMutationKind;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Support\Internal\CanonicalJson;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class SearchProjectionMutation
{
    /** @var array<string, mixed> */
    public array $document;

    /** @param array<string, mixed> $document Explicit privacy-minimal projection, never a model/wire payload. */
    public function __construct(
        public string $destinationId,
        public string $documentId,
        public SpaceId $space,
        public ?TenantKey $tenant,
        public int $generation,
        public int $revision,
        public ProjectionMutationKind $kind,
        array $document,
        public string $idempotencyKey,
    ) {
        if ($destinationId === '' || $documentId === '' || $idempotencyKey === '' || $generation < 1 || $revision < 1
            || ($kind === ProjectionMutationKind::Delete && $document !== [])) {
            throw new InvalidArgumentException('SEARCH_PROJECTION_MUTATION_INVALID');
        }
        $this->document = ImmutableJson::object($document);
    }

    /** Delivery identity is deliberately excluded: equal version/content is idempotent across recovery. */
    public function contentHash(): string
    {
        return hash('sha256', json_encode(CanonicalJson::of([
            'destination' => $this->destinationId, 'document_id' => $this->documentId,
            'space' => $this->space->value, 'tenant' => $this->tenant?->value,
            'generation' => $this->generation, 'revision' => $this->revision,
            'kind' => $this->kind->value, 'document' => $this->document,
        ]), JSON_THROW_ON_ERROR));
    }
}
