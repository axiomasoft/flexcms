<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Data;

use Chatom\Capabilities\Contracts\CapabilityEvaluator;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A plugin capability: the key of space features and channel type flags, its compile-time state evaluator and
 * the default of spaces that do not set the feature.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class CapabilityDefinition
{
    /**
     * @param  string  $id  e.g. 'badges'
     * @param  class-string<CapabilityEvaluator>|null  $evaluator  null: enabled while the space feature is on
     * @param  string|null  $diagnosticCode  e.g. 'CAP-ATT-001': reported when the capability is incomplete; its `-010` sibling when a space disables it
     * @param  string|null  $remediation  what the operator does about an incomplete capability
     */
    public function __construct(
        public string $id,
        public ?string $evaluator = null,
        public bool $defaultEnabled = false,
        public ?string $diagnosticCode = null,
        public ?string $remediation = null,
    ) {}
}
