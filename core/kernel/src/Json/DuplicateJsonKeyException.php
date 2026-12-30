<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Json;

use JsonException;

final class DuplicateJsonKeyException extends JsonException
{
    public function __construct()
    {
        parent::__construct('JSON object contains a duplicate member name.', 400);
    }
}
