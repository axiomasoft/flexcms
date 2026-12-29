<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use Illuminate\Http\Request;

final readonly class SiteInput
{
    private function __construct(public ?string $domain, public ?SiteKey $key) {}

    public static function http(Request $request): self
    {
        $host = $request->headers->all('host');
        $rawHost = $host[0] ?? null;
        $server = (string) $request->server->get('SERVER_NAME');
        if (count($host) !== 1 || ! is_string($rawHost) || $request->headers->has('forwarded') || $request->headers->has('x-forwarded-host')
            || $request->headers->has('x-forwarded-proto') || ! $request->isSecure() || $request->server->getInt('SERVER_PORT') !== 443) {
            throw new Denied('domain', 404);
        }
        $name = str_ends_with($rawHost, ':443') ? substr($rawHost, 0, -4) : $rawHost;
        $ascii = self::normalize($server);
        if (self::normalize($name) !== $ascii) {
            throw new Denied('domain', 404);
        }

        return new self($ascii, null);
    }

    public static function normalize(string $name): string
    {
        if ($name === '') {
            throw new Denied('domain', 404);
        }
        $ascii = idn_to_ascii($name, IDNA_USE_STD3_RULES | IDNA_NONTRANSITIONAL_TO_ASCII);
        if ($ascii === false || $ascii === '' || str_ends_with($ascii, '.') || filter_var($ascii, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new Denied('domain', 404);
        }

        return strtolower($ascii);
    }

    public static function registered(SiteKey $key): self
    {
        return new self(null, $key);
    }
}
