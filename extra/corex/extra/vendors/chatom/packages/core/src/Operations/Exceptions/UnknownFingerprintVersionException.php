<?php

declare(strict_types=1);

namespace Chatom\Operations\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * The caller presented a fingerprint version this deployment does not read.
 * Nothing is written. The version number stays off the message so diagnostics
 * cannot grow a label per rejected integer.
 */
#[Api(since: '1.0')]
final class UnknownFingerprintVersionException extends ChatomException
{
    public function __construct(public readonly int $version)
    {
        parent::__construct(
            ErrorCode::FingerprintVersion->value,
            ErrorCode::FingerprintVersion->category(), 'Fingerprint version is not supported.',
            ['version' => $version],
        );
    }
}
