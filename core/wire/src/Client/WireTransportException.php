<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Client;

use FlexCMS\Wire\WireError;

final class WireTransportException extends WireError
{
    public static function timeout(): self
    {
        return new self('deadline_exceeded', 504, 'The Wire transport timed out.', true);
    }

    public static function unavailable(): self
    {
        return new self('wire_unavailable', 503, 'The Wire transport is unavailable.', true);
    }
}
