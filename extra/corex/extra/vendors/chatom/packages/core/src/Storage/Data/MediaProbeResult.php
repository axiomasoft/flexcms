<?php

declare(strict_types=1);

namespace Chatom\Storage\Data;

use Chatom\Documents\Internal\ImmutableJson;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** The server-authoritative facts a media probe found about an upload (e.g. `duration_ms` of a voice-message file). */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class MediaProbeResult
{
    /** @param array<string, mixed> $facts server-authoritative facts; a probe may add structured ones (e.g. a waveform's peaks) */
    public function __construct(array $facts = [])
    {
        $this->facts = ImmutableJson::object($facts);
    }

    /** @var array<string, mixed> */
    public array $facts;

    public function with(string $key, int|float|string|bool|null $value): self
    {
        return new self([...$this->facts, $key => $value]);
    }
}
