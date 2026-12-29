<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Operations\Contracts\ReceiptPolicy as PublicReceiptPolicy;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptStrategy;
use Chatom\Operations\Pipeline\Phase;
use Packman\Attributes\Internal;
use WeakMap;

#[Internal]
final readonly class CompiledPipeline
{
    /**
     * @param  list<CompiledStage>  $stages  phase order, then compiled order within the phase
     * @param  class-string<ReceiptStrategy|PublicReceiptPolicy>|null  $receipts
     * @param  string|null  $owner  plugin id of a plugin operation
     */
    public function __construct(
        public string $operation,
        public array $stages,
        public ?string $receipts,
        public ?string $owner = null,
    ) {}

    /** @return list<CompiledStage> */
    public function phase(Phase $phase): array
    {
        // Keep derived data outside the definitions codec. Replacing a compiled
        // graph in a long-lived worker also releases its phase index.
        /** @var WeakMap<self, array<string, list<CompiledStage>>> $indexes */
        static $indexes = new WeakMap;

        if (! isset($indexes[$this])) {
            $byPhase = [];
            foreach ($this->stages as $stage) {
                $byPhase[$stage->phase->value][] = $stage;
            }
            $indexes[$this] = $byPhase;
        }

        return $indexes[$this][$phase->value] ?? [];
    }

    /**
     * One line per stage, e.g. "message.send  validate  core.validate-content  Chatom\…\ValidateContent".
     * Printed by chatom:pipelines and used as golden output in tests.
     *
     * @return list<string>
     */
    public function describe(): array
    {
        return array_map(
            fn (CompiledStage $stage): string => sprintf(
                '%s  %s  %s  %s%s',
                $this->operation,
                $stage->phase->value,
                $stage->id,
                $stage->handler,
                $this->conditions($stage),
            ),
            $this->stages,
        );
    }

    private function conditions(CompiledStage $stage): string
    {
        $parts = [];

        if ($stage->requires !== null) {
            $parts[] = 'requires='.$stage->requires;
        }

        if ($stage->channelTypes !== []) {
            $parts[] = 'channel_types='.implode(',', $stage->channelTypes);
        }

        if ($stage->spaces !== []) {
            $parts[] = 'spaces='.implode(',', $stage->spaces);
        }

        return $parts === [] ? '' : '  ['.implode(' ', $parts).']';
    }
}
