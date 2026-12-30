<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Binds an input DTO property or parameter to a REST route placeholder (`{name}`).
 * When `$name` is null the property or parameter name is used.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class FromRoute
{
    private const string NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D';

    /**
     * @throws InvalidArgumentException when the placeholder name is malformed
     */
    public function __construct(public ?string $name = null)
    {
        if ($name !== null && preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf('FromRoute name "%s" is not a valid route placeholder.', $name));
        }
    }
}
