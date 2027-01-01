<?php

declare(strict_types=1);

namespace App\Composition;

use InvalidArgumentException;

/** An edition may offer capabilities without enabling any of them at boot. */
final readonly class EditionManifest
{
    /** @param list<string> $enabledCapabilities */
    private function __construct(public Edition $edition, public array $enabledCapabilities) {}

    public static function read(string $path): self
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new InvalidArgumentException("Cannot read edition manifest $path.");
        }

        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_string($data['edition'] ?? null)) {
            throw new InvalidArgumentException('edition.json must declare an edition.');
        }
        $edition = Edition::from($data['edition']);
        $capabilities = $data['enabledCapabilities'] ?? [];
        if (! is_array($capabilities) || ! array_is_list($capabilities)
            || array_any($capabilities, static fn (mixed $name): bool => ! is_string($name) || $name === '')) {
            throw new InvalidArgumentException('enabledCapabilities must be a list of capability names.');
        }

        /** @var list<string> $capabilities */
        return new self($edition, $capabilities);
    }
}
