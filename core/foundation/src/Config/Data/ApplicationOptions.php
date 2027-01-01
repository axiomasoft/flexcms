<?php

declare(strict_types=1);

namespace Flex\Foundation\Config\Data;

use Packman\Config\Exceptions\InvalidConfiguration;
use SensitiveParameter;

/** Read only the host fields used by platform services. Laravel owns the rest of app.php. */
final readonly class ApplicationOptions
{
    public function __construct(
        #[SensitiveParameter] public ?string $key,
        public string $url,
        public bool $debug,
    ) {}

    /** @param array<string, mixed> $values */
    public static function fromArray(#[SensitiveParameter] array $values): self
    {
        $key = $values['key'] ?? null;
        $url = $values['url'] ?? 'http://localhost';
        $debug = $values['debug'] ?? false;
        if ($key !== null && ! is_string($key)) {
            throw InvalidConfiguration::forMessage('app.key must be a string or null.');
        }
        if (! is_string($url) || $url === '') {
            throw InvalidConfiguration::forMessage('app.url must be a non-empty string.');
        }
        if (! is_bool($debug)) {
            throw InvalidConfiguration::forMessage('app.debug must be a boolean.');
        }

        return new self($key, $url, $debug);
    }
}
