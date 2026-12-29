<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

use Chatom\Support\Internal\Values;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\Response;

/** RFC 9457 HTTP representation of a transport-neutral failure. */
#[Internal]
final class Problem
{
    /** @param array<string, mixed> $extra
     * @param  array<string, string|list<string>>  $headers
     */
    public static function json(string $code, int $status, string $detail, array $extra = [], ?Request $request = null, array $headers = []): JsonResponse
    {
        $request ??= resolve('request');

        return new JsonResponse([
            ...$extra,
            'type' => 'urn:chatom:problem:'.$code,
            'title' => Response::$statusTexts[$status] ?? 'Error',
            'status' => $status,
            'detail' => $detail,
            'code' => $code,
            'instance' => $request->getPathInfo(),
        ], $status, [...$headers, 'Content-Type' => 'application/problem+json']);
    }

    /** @param array<string, list<string>> $errors
     * @return list<array{pointer: string, detail: string}>
     */
    public static function errors(array $errors): array
    {
        $result = [];
        foreach ($errors as $key => $messages) {
            $segments = array_map(static fn (string $segment): string => rawurlencode(str_replace(['~', '/'], ['~0', '~1'], $segment)), explode('.', Values::string($key)));
            foreach ($messages as $message) {
                $result[] = ['pointer' => '#/'.implode('/', $segments), 'detail' => $message];
            }
        }

        return $result;
    }
}
