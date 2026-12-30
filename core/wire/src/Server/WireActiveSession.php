<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Server;

use FlexCMS\Wire\WireError;

final readonly class WireActiveSession
{
    /** @var list<string> */
    public const array DEFAULT_CHANNELS = [
        'web_session',
        'oauth_token',
        'ws_reverb',
        'mcp_session',
        'queue_job',
    ];

    /** @param list<string> $allowedChannels */
    public function __construct(
        public string $key,
        public string $channel,
        array $allowedChannels = self::DEFAULT_CHANNELS,
        string $deniedErrorCode = 'wire_session_denied',
    ) {
        if (
            preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $key) !== 1
            || ! in_array($channel, $allowedChannels, true)
        ) {
            throw self::denied($deniedErrorCode);
        }
    }

    /** @param list<string> $allowedChannels */
    public static function from(
        mixed $key,
        mixed $channel,
        array $allowedChannels = self::DEFAULT_CHANNELS,
        string $deniedErrorCode = 'wire_session_denied',
    ): self {
        if (! is_string($key) || ! is_string($channel)) {
            throw self::denied($deniedErrorCode);
        }

        return new self($key, $channel, $allowedChannels, $deniedErrorCode);
    }

    private static function denied(string $errorCode): WireError
    {
        return new WireError($errorCode, 403, 'A current active role session is required.');
    }
}
