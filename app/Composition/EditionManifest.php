<?php

declare(strict_types=1);

namespace App\Composition;

use InvalidArgumentException;

/** An edition may offer capabilities without enabling any of them at boot. */
final readonly class EditionManifest
{
    /** @param list<Capability> $enabledCapabilities */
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
        $edition = Edition::tryFrom($data['edition']) ?? throw new InvalidArgumentException('Unknown edition.');
        $capabilities = array_key_exists('enabledCapabilities', $data) ? $data['enabledCapabilities'] : [];
        if (! is_array($capabilities) || ! array_is_list($capabilities)) {
            throw new InvalidArgumentException('enabledCapabilities must be a list of capability names.');
        }

        $enabled = [];
        foreach ($capabilities as $name) {
            $capability = is_string($name) ? Capability::tryFrom($name) : null;
            if ($capability === null || ! $capability->availableFor($edition)) {
                throw new InvalidArgumentException("Invalid enabledCapabilities entry for {$edition->value}.");
            }
            if (isset($enabled[$capability->value])) {
                throw new InvalidArgumentException("Duplicate enabled capability {$capability->value}.");
            }
            $enabled[$capability->value] = $capability;
        }

        return new self($edition, array_values($enabled));
    }
}
