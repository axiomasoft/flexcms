<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Data;

use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Read-only doctor report. Never mutates state.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DoctorReport
{
    /**
     * @param  list<DoctorFinding>  $findings
     * @param  array<string, array<string, mixed>>  $slices
     */
    public function __construct(
        public bool $ok,
        public array $findings,
        array $slices,
        public string $space,
        public string $generatedAt,
    ) {
        $this->slices = array_map(
            static fn (mixed $slice): array => ImmutableJson::object(Values::record($slice)),
            ImmutableJson::object($slices),
        );
    }

    /** @var array<string, array<string, mixed>> */
    public array $slices;

    /**
     * @return array{ok: bool, space: string, generated_at: string, findings: list<array<string, string>>, slices: array<string, array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'space' => $this->space,
            'generated_at' => $this->generatedAt,
            'findings' => array_map(
                static fn (DoctorFinding $finding): array => $finding->toArray(),
                $this->findings,
            ),
            'slices' => $this->slices,
        ];
    }
}
