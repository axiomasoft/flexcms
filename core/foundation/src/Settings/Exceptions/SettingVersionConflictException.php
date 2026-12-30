<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Settings\Exceptions;

use RuntimeException;

final class SettingVersionConflictException extends RuntimeException
{
    public function __construct(
        public readonly string $namespace,
        public readonly string $settingKey,
        public readonly int $expectedVersion,
        public readonly ?int $actualVersion,
    ) {
        parent::__construct(sprintf(
            'Optimistic lock conflict for setting "%s.%s": expected version %d, found %s.',
            $namespace,
            $settingKey,
            $expectedVersion,
            $actualVersion === null ? 'missing' : (string) $actualVersion,
        ), 409);
    }
}
