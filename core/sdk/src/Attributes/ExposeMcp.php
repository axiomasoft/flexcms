<?php

declare(strict_types=1);

namespace Flex\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Exposes an operation as an MCP tool (`<domain>_<verb>_<noun>`).
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeMcp
{
    public const string NAME_PATTERN = '/^(?!mcp__)[a-z][a-z0-9_]{2,63}$/D';

    /**
     * Reserved prefixes are checked independently of the transport naming convention.
     */
    public const array FORBIDDEN_PREFIXES = ['soc_', 'comms_', 'tsk_', 'cns_', 'att_'];

    /**
     * @throws InvalidArgumentException when the exposure violates the MCP naming contract
     */
    public function __construct(
        public string $name,
        public string $description,
        public bool $readOnlyHint = false,
        public bool $destructiveHint = false,
        public bool $idempotentHint = false,
        public bool $openWorldHint = false,
        public bool $pinnedDiscovery = false,
        public bool $useOperationId = false,
    ) {
        // A host may publish its canonical operation identifier. In that case
        // the compiler also checks exact equality with the declared operation.
        if ($useOperationId && preg_match(Operation::ID_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('An operation-backed tool requires a canonical operation id.');
        }
        if (! $useOperationId && preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'ExposeMcp name "%s" must match ^(?!mcp__)[a-z][a-z0-9_]{2,63}$ (no dots, max 64 chars).',
                $name,
            ));
        }

        foreach (self::FORBIDDEN_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                throw new InvalidArgumentException(sprintf(
                    'ExposeMcp name "%s" uses the forbidden cryptic prefix "%s".',
                    $name,
                    $prefix,
                ));
            }
        }

        if (trim($description) === '') {
            throw new InvalidArgumentException(sprintf('ExposeMcp "%s" requires a non-empty description.', $name));
        }

        if ($readOnlyHint && $destructiveHint) {
            throw new InvalidArgumentException(sprintf(
                'ExposeMcp "%s" cannot be both readOnlyHint and destructiveHint.',
                $name,
            ));
        }
    }
}
