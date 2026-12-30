<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Settings\Exceptions;

use FlexCMS\Foundation\Errors\Enums\CoreErrorCode;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

/**
 * Quota: `sys_settings.value` ≤ 64 KB encoded.
 */
#[Api(since: '1.0')]
final class SettingValueTooLargeException extends CodedException
{
    public function __construct(string $namespace, string $key, int $bytes, int $limit)
    {
        parent::__construct(sprintf(
            'Setting %s.%s value is %d bytes, exceeding the %d byte quota.',
            $namespace,
            $key,
            $bytes,
            $limit,
        ));
    }

    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(code: CoreErrorCode::SettingValueTooLargeException, category: ErrorCategory::Validation, retryable: false);
    }
}
