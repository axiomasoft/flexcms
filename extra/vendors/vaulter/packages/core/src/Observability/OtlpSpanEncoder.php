<?php

declare(strict_types=1);

namespace Vaulter\Observability;

use Packman\Attributes\Internal;

/**
 * @phpstan-type SpanLink array{traceId: string, spanId: string, flags: int}
 * @phpstan-type RecordedSpan array{
 *     traceId: string,
 *     spanId: string,
 *     parentSpanId: ?string,
 *     name: string,
 *     kind: int,
 *     startTimeUnixNano: int,
 *     endTimeUnixNano: int,
 *     attributes: array<string, scalar>,
 *     links: list<SpanLink>,
 *     statusCode: int,
 *     statusMessage: string
 * }
 */
#[Internal]
final class OtlpSpanEncoder
{
    private const int STATUS_UNSET = 0;

    private const int STATUS_OK = 1;

    private const int STATUS_ERROR = 2;

    /** @param list<RecordedSpan> $spans */
    public static function encode(array $spans, string $serviceName): string
    {
        $encodedSpans = '';
        foreach ($spans as $span) {
            $encodedSpans .= ProtobufFields::lengthDelimitedField(2, self::encodeSpan($span));
        }

        $scope = ProtobufFields::lengthDelimitedField(1, 'vaulter.core');
        $scopeSpans = ProtobufFields::lengthDelimitedField(1, $scope).$encodedSpans;

        $resource = ProtobufFields::lengthDelimitedField(1, self::encodeKeyValue('service.name', $serviceName));
        $resourceSpans = ProtobufFields::lengthDelimitedField(1, $resource)
            .ProtobufFields::lengthDelimitedField(2, $scopeSpans);

        return ProtobufFields::lengthDelimitedField(1, $resourceSpans);
    }

    /** @param RecordedSpan $span */
    private static function encodeSpan(array $span): string
    {
        $out = ProtobufFields::lengthDelimitedField(1, (string) hex2bin($span['traceId']))
            .ProtobufFields::lengthDelimitedField(2, (string) hex2bin($span['spanId']));

        if ($span['parentSpanId'] !== null) {
            $out .= ProtobufFields::lengthDelimitedField(4, (string) hex2bin($span['parentSpanId']));
        }

        $out .= ProtobufFields::lengthDelimitedField(5, $span['name'])
            .ProtobufFields::varintField(6, $span['kind'])
            .ProtobufFields::fixed64Field(7, $span['startTimeUnixNano'])
            .ProtobufFields::fixed64Field(8, $span['endTimeUnixNano']);

        foreach ($span['attributes'] as $key => $value) {
            $out .= ProtobufFields::lengthDelimitedField(9, self::encodeKeyValue($key, $value));
        }

        foreach ($span['links'] as $link) {
            $encodedLink = ProtobufFields::lengthDelimitedField(1, (string) hex2bin($link['traceId']))
                .ProtobufFields::lengthDelimitedField(2, (string) hex2bin($link['spanId']))
                .ProtobufFields::fixed32Field(6, $link['flags']);
            $out .= ProtobufFields::lengthDelimitedField(13, $encodedLink);
        }

        $status = '';
        if ($span['statusMessage'] !== '') {
            $status .= ProtobufFields::lengthDelimitedField(2, $span['statusMessage']);
        }
        $status .= ProtobufFields::varintField(3, $span['statusCode'] === self::STATUS_ERROR ? self::STATUS_ERROR : ($span['statusCode'] === self::STATUS_OK ? self::STATUS_OK : self::STATUS_UNSET));

        return $out.ProtobufFields::lengthDelimitedField(15, $status);
    }

    private static function encodeKeyValue(string $key, int|float|string|bool $value): string
    {
        $any = match (true) {
            is_bool($value) => ProtobufFields::varintField(2, $value ? 1 : 0),
            is_int($value) => ProtobufFields::varintField(3, $value),
            is_float($value) => ProtobufFields::doubleField(4, $value),
            default => ProtobufFields::lengthDelimitedField(1, $value),
        };

        return ProtobufFields::lengthDelimitedField(1, $key)
            .ProtobufFields::lengthDelimitedField(2, $any);
    }
}
