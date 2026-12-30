<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Settings\Exceptions;

use InvalidArgumentException;

final class SettingSecretDowngradeException extends InvalidArgumentException
{
    public function __construct(
        public readonly string $namespace,
        public readonly string $settingKey,
        string $message = '',
    ) {
        parent::__construct(
            $message !== '' ? $message : sprintf(
                'Cannot downgrade secret classification for setting "%s.%s".',
                $namespace,
                $settingKey,
            ),
        );
    }
}
