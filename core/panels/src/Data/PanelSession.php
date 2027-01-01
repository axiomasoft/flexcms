<?php

declare(strict_types=1);

namespace Flex\Panels\Data;

use Packman\Attributes\Api;
use Packman\Config\Exceptions\InvalidConfiguration;

/** Laravel owns the session store. The panel owns its cookie namespace. */
#[Api(since: '2.0')]
final readonly class PanelSession
{
    public const string DEFAULT_COOKIE = '__Host-staff_sid';

    private function __construct(public string $cookie) {}

    /** @param array<string, mixed> $session */
    public static function fromArray(array $session): self
    {
        $cookie = array_key_exists('staff_cookie', $session) ? $session['staff_cookie'] : self::DEFAULT_COOKIE;
        if (! is_string($cookie) || preg_match('/\A[A-Za-z0-9_-]+\z/D', $cookie) !== 1 || $cookie === '__Host-') {
            throw InvalidConfiguration::forMessage('session.staff_cookie requires a non-empty cookie name with letters, digits, hyphens or underscores.');
        }

        // Local HTTP omits the host prefix. Neither transport may alias a public cookie.
        foreach (['cookie', 'customer_cookie'] as $key) {
            $other = $session[$key] ?? null;
            if (is_string($other) && self::withoutHostPrefix($other) === self::withoutHostPrefix($cookie)) {
                throw InvalidConfiguration::forMessage("session.staff_cookie must be distinct from session.$key.");
            }
        }

        return new self($cookie);
    }

    public function cookieFor(bool $secure): string
    {
        return $secure ? $this->cookie : self::withoutHostPrefix($this->cookie);
    }

    private static function withoutHostPrefix(string $cookie): string
    {
        return str_starts_with($cookie, '__Host-') ? substr($cookie, strlen('__Host-')) : $cookie;
    }
}
