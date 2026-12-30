<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Signing;

use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Json\JsonObject;
use FlexCMS\Kernel\Json\StreamingJsonLexer;
use FlexCMS\Wire\WireError;
use JsonException;

final readonly class WireContextHeader
{
    public function __construct(private WireHeaderConfig $config, private JcsCanonicalizer $jcs) {}

    public function encode(WireContext $context): string
    {
        return self::base64Url($this->jcs->canonicalize(json_encode($context->claims(), JSON_THROW_ON_ERROR), true));
    }

    public function decode(string $raw, bool $accountLevel): WireContext
    {
        if (preg_match('/\A[A-Za-z0-9_-]{1,4096}\z/', $raw) !== 1) {
            throw new WireError('invalid_context', 401, 'Invalid Wire context header.');
        }

        $json = base64_decode(strtr($raw, '-_', '+/'), true);
        try {
            if ($json === false || self::base64Url($json) !== $raw) {
                throw new WireError('invalid_context', 401, 'Invalid Wire context encoding.');
            }
            $parsed = StreamingJsonLexer::scan($json, true);
            if (! $parsed instanceof JsonObject || $this->jcs->canonicalizeValue($parsed, true) !== $json) {
                throw new WireError('invalid_context', 401, 'Invalid Wire context encoding.');
            }
            $claims = self::toArray($parsed);
        } catch (JsonException) {
            throw new WireError('invalid_context', 401, 'Invalid Wire context encoding.');
        }
        if (! is_array($claims) || ! str_starts_with($json, '{')) {
            throw new WireError('invalid_context', 401, 'Invalid Wire context claims.');
        }

        /** @var array<string, mixed> $claims */
        return WireContext::fromClaims($claims, $this->config, $accountLevel);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function toArray(mixed $value): mixed
    {
        if ($value instanceof JsonObject) {
            $claims = [];
            foreach ($value->members as $key => $member) {
                $claims[(string) $key] = self::toArray($member);
            }

            return $claims;
        }
        if (is_array($value)) {
            return array_map(self::toArray(...), $value);
        }

        return $value;
    }
}
