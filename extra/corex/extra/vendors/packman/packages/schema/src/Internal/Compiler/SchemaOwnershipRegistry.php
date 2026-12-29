<?php

declare(strict_types=1);

namespace Packman\Schema\Internal\Compiler;

use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Schema\Contracts\Compiler\SchemaOwnership;

#[Internal]
final class SchemaOwnershipRegistry implements SchemaOwnership
{
    /** @var array<string, string> noun => owner */
    private array $nouns = [];

    /** @var array<string, int> noun => registration ordinal */
    private array $nounOrder = [];

    /** @var array<string, array{owner: string, length: int, order: int}> plural => winning noun metadata */
    private array $plurals = [];

    private int $nextOrder = 0;

    /** @var array<string, string|null> logical table => owner, memoized */
    private array $resolved = [];

    public function __construct(private readonly string $configPath = 'packman.schema.nouns', private readonly ?SchemaOwnership $fallback = null) {}

    public function declare(string $owner, array $nouns): void
    {
        if (trim($owner) === '') {
            throw new InvalidConfiguration(["{$this->configPath}: owner must be a non-empty string"]);
        }

        foreach ($nouns as $noun) {
            if (preg_match('/\A[a-z][a-z0-9]*(_[a-z0-9]+)*\z/', $noun) !== 1) {
                throw new InvalidConfiguration(["{$this->configPath}.{$owner}: '{$noun}' is not a lower-case snake noun"]);
            }

            $current = $this->nouns[$noun] ?? null;

            if ($current !== null && $current !== $owner) {
                throw new InvalidConfiguration(["{$this->configPath}.{$owner}: noun '{$noun}' is already owned by '{$current}'"]);
            }
        }

        foreach ($nouns as $noun) {
            if (isset($this->nouns[$noun])) {
                continue;
            }

            $order = $this->nextOrder++;
            $length = strlen($noun);
            $this->nouns[$noun] = $owner;
            $this->nounOrder[$noun] = $order;

            $plural = Str::plural($noun);
            $existing = $this->plurals[$plural] ?? null;

            if ($existing === null || $length > $existing['length']) {
                $this->plurals[$plural] = [
                    'owner' => $owner,
                    'length' => $length,
                    'order' => $order,
                ];
            }
        }

        $this->resolved = [];
    }

    public function ownerOf(string $logical): ?string
    {
        if (array_key_exists($logical, $this->resolved)) {
            return $this->resolved[$logical] ?? $this->fallback?->ownerOf($logical);
        }

        $owner = null;
        $longest = 0;
        $exact = false;
        $bestOrder = PHP_INT_MAX;

        if (isset($this->nouns[$logical])) {
            $owner = $this->nouns[$logical];
            $longest = strlen($logical);
            $exact = true;
            $bestOrder = $this->nounOrder[$logical];
        }

        $pluralMatch = $this->plurals[$logical] ?? null;

        if ($pluralMatch !== null) {
            $length = $pluralMatch['length'];

            if ($length > $longest || ($length === $longest && ! $exact && $pluralMatch['order'] < $bestOrder)) {
                $owner = $pluralMatch['owner'];
                $longest = $length;
                $exact = false;
                $bestOrder = $pluralMatch['order'];
            }
        }

        $cursor = $logical;

        while (($underscore = strrpos($cursor, '_')) !== false) {
            $cursor = substr($cursor, 0, $underscore);
            $length = strlen($cursor);

            if ($length < $longest) {
                break;
            }

            if (isset($this->nouns[$cursor])) {
                $order = $this->nounOrder[$cursor];

                if ($length > $longest || ($length === $longest && ! $exact && $order < $bestOrder)) {
                    $owner = $this->nouns[$cursor];
                }

                break;
            }
        }

        $this->resolved[$logical] = $owner;

        return $owner ?? $this->fallback?->ownerOf($logical);
    }

    public function owners(): array
    {
        $owners = $this->fallback?->owners() ?? [];
        /** @var array<string, array<string, true>> $seen */
        $seen = [];

        foreach ($owners as $owner => $nouns) {
            $seen[$owner] = array_fill_keys($nouns, true);
        }

        foreach ($this->nouns as $noun => $owner) {
            if (! isset($seen[$owner][$noun])) {
                $owners[$owner][] = $noun;
                $seen[$owner][$noun] = true;
            }
        }

        return $owners;
    }
}
