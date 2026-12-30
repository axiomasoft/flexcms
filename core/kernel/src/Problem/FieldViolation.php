<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Problem;

final readonly class FieldViolation
{
    public function __construct(
        public string $pointer,
        public string $code,
        public string $detail,
    ) {}
}
