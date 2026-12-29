<?php

declare(strict_types=1);

namespace Chatom\Operations\Pipeline;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Declaration of one stage: scalars and class names only, so it survives the definitions cache. Nothing is
 * validated here — the pipeline compiler reports every problem of every definition at once.
 *
 *     StageDefinition::make('voice-message.probe')
 *         ->for('message.send')
 *         ->in(Phase::Validate)
 *         ->after(CoreStages::VALIDATE_CONTENT)
 *         ->effects(Effects::Admission)
 *         ->handledBy(ProbeVoiceMessage::class);
 *
 * Without after()/before() a stage runs after the last core stage of its phase.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class StageDefinition
{
    /**
     * @param  list<string>  $operations
     * @param  class-string<Stage>|null  $handler
     * @param  list<string>  $after
     * @param  list<string>  $before
     * @param  list<string>  $channelTypes  empty = every channel type
     * @param  list<string>  $spaces  empty = every space
     */
    public function __construct(
        public string $id,
        public array $operations = [],
        public ?Phase $phase = null,
        public ?string $handler = null,
        public array $after = [],
        public array $before = [],
        public ?string $requires = null,
        public Effects $effects = Effects::None,
        public array $channelTypes = [],
        public array $spaces = [],
    ) {}

    public static function make(string $id): self
    {
        return new self($id);
    }

    public function for(string ...$operations): self
    {
        return $this->with(operations: $this->merge($this->operations, $operations));
    }

    public function in(Phase $phase): self
    {
        return $this->with(phase: $phase);
    }

    /** @param  class-string<Stage>  $handler */
    public function handledBy(string $handler): self
    {
        return $this->with(handler: $handler);
    }

    public function after(string ...$ids): self
    {
        return $this->with(after: $this->merge($this->after, $ids));
    }

    public function before(string ...$ids): self
    {
        return $this->with(before: $this->merge($this->before, $ids));
    }

    /** Run only in spaces where this capability is enabled for writes. */
    public function requires(string $capability): self
    {
        return $this->with(requires: $capability);
    }

    public function effects(Effects $effects): self
    {
        return $this->with(effects: $effects);
    }

    public function onlyFor(?string $channelType = null, ?string $space = null): self
    {
        return $this->with(
            channelTypes: $channelType === null ? $this->channelTypes : $this->merge($this->channelTypes, [$channelType]),
            spaces: $space === null ? $this->spaces : $this->merge($this->spaces, [$space]),
        );
    }

    /**
     * @param  class-string<Stage>|null  $handler
     * @param  list<string>|null  $operations
     * @param  list<string>|null  $after
     * @param  list<string>|null  $before
     * @param  list<string>|null  $channelTypes
     * @param  list<string>|null  $spaces
     */
    private function with(
        ?array $operations = null,
        ?Phase $phase = null,
        ?string $handler = null,
        ?array $after = null,
        ?array $before = null,
        ?string $requires = null,
        ?Effects $effects = null,
        ?array $channelTypes = null,
        ?array $spaces = null,
    ): self {
        return new self(
            id: $this->id,
            operations: $operations ?? $this->operations,
            phase: $phase ?? $this->phase,
            handler: $handler ?? $this->handler,
            after: $after ?? $this->after,
            before: $before ?? $this->before,
            requires: $requires ?? $this->requires,
            effects: $effects ?? $this->effects,
            channelTypes: $channelTypes ?? $this->channelTypes,
            spaces: $spaces ?? $this->spaces,
        );
    }

    /**
     * @param  list<string>  $current
     * @param  array<array-key, string>  $added
     * @return list<string>
     */
    private function merge(array $current, array $added): array
    {
        $merged = array_values(array_unique([...$current, ...$added]));
        sort($merged);

        return $merged;
    }
}
