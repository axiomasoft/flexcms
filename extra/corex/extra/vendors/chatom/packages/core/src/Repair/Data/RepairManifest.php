<?php

declare(strict_types=1);

namespace Chatom\Repair\Data;

use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Enums\RepairOutcome;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Write-free dry-run receipt. Bodies and row contents are never included.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class RepairManifest
{
    public const string SCHEMA = 'chatom-repair-manifest/v1';

    /**
     * @param  list<string>  $ids
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public Projection $projection,
        public string $spaceId,
        public array $ids,
        public int $count,
        public int $drifted,
        public string $digest,
        public RepairOutcome $outcome,
        public ?string $checkpoint = null,
        public ?string $reason = null,
        array $extra = [],
    ) {
        $this->extra = ImmutableJson::object($extra);
    }

    /** @var array<string, mixed> */
    public array $extra;

    /**
     * @param  list<string>  $ids
     */
    public static function digestFor(string $spaceId, Projection $projection, array $ids): string
    {
        $canonical = [$spaceId, $projection->value, $ids];

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    public static function digestForScope(RepairScope $scope): string
    {
        return self::digestFor($scope->spaceId, $scope->projection, $scope->canonicalIds());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'projection' => $this->projection->value,
            'space' => $this->spaceId,
            'count' => $this->count,
            'drifted' => $this->drifted,
            'digest' => $this->digest,
            'checkpoint' => $this->checkpoint,
            'outcome' => $this->outcome->value,
            'reason' => $this->reason,
            'ids' => $this->ids,
            'extra' => $this->extra,
        ];
    }
}
