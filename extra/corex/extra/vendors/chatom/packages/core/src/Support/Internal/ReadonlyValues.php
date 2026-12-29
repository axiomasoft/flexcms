<?php

declare(strict_types=1);

namespace Chatom\Support\Internal;

use InvalidArgumentException;
use Packman\Attributes\Internal;
use ReflectionClass;

/** Keeps contributor payload lists without retaining a mutable object. */
#[Internal]
final class ReadonlyValues
{
    /**
     * @param  array<array-key, mixed>  $groups
     * @return array<string, list<object>>
     */
    public static function groups(array $groups): array
    {
        $stored = [];

        foreach ($groups as $key => $items) {
            if (! is_string($key) || ! is_array($items)) {
                throw new InvalidArgumentException('CONTRIBUTION_GROUP_INVALID');
            }

            $stored[$key] = [];

            foreach ($items as $item) {
                if (! is_object($item) || ! new ReflectionClass($item)->isReadOnly()) {
                    throw new InvalidArgumentException('CONTRIBUTION_MUTABLE');
                }

                $stored[$key][] = $item;
            }
        }

        return $stored;
    }
}
