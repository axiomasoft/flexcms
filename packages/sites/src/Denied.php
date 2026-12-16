<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

final class Denied extends \RuntimeException
{
    public function __construct(string $reason = 'forbidden', int $status = 403)
    {
        parent::__construct($reason, $status);
    }
}
