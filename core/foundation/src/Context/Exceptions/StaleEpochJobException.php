<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Exceptions;

use RuntimeException;

final class StaleEpochJobException extends RuntimeException
{
    public const string ERROR_CODE = 'stale_epoch_job';

    public function __construct(
        public readonly string $expectedEpoch,
        public readonly string $actualEpoch,
    ) {
        parent::__construct(sprintf(
            '[%s] Queue job restore epoch (%s) does not match current epoch (%s).',
            self::ERROR_CODE,
            $actualEpoch,
            $expectedEpoch,
        ));
    }
}
