<?php

declare(strict_types=1);

namespace Packman\Schema\Data\Migration;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use Packman\Schema\Exceptions\SchemaSetException;

/**
 * One package-owned directory of migrations that always runs together on one kind of database.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class SchemaSet
{
    /**
     * @param  list<string>  $drivers
     * @param  list<string>  $requires  Composer packages that contribute schema sets
     * @param  list<string>  $prerequisiteSets  Full schema set IDs to migrate before this set
     */
    public function __construct(
        public string $package,
        public string $name,
        public SchemaScope $scope,
        public string $path,
        public int $version,
        public array $drivers = ['pgsql'],
        public SchemaLifecycle $lifecycle = SchemaLifecycle::Platform,
        public array $requires = [],
        public ?string $connection = null,
        public array $prerequisiteSets = [],
    ) {
        if (preg_match('/\A[a-z0-9_.-]+\/[a-z0-9_.-]+\z/', $package) !== 1 || $path === '' || ! self::absolutePath($path) || $connection === ''
            || preg_match('/\A[a-z0-9-]+\z/', $name) !== 1 || $version < 1 || ! self::validDrivers($drivers)
            || ($scope === SchemaScope::Dedicated) !== ($connection !== null)) {
            throw SchemaSetException::invalidSet($package.':'.$name);
        }

        foreach ($prerequisiteSets as $id) {
            if (preg_match('/\A[a-z0-9_.-]+\/[a-z0-9_.-]+:[a-z0-9-]+\z/', $id) !== 1) {
                throw SchemaSetException::invalidPrerequisite($this->id(), 'expected a full package:set ID');
            }
        }
    }

    /** @param  list<string>  $drivers */
    private static function validDrivers(array $drivers): bool
    {
        if ($drivers === []) {
            return false;
        }

        return array_all(
            $drivers,
            static fn (string $driver): bool => preg_match('/\A[a-z][a-z0-9_-]*\z/', $driver) === 1,
        );
    }

    public function id(): string
    {
        return $this->package.':'.$this->name;
    }

    private static function absolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\\\')
            || preg_match('~\A[a-zA-Z]:[\\\\/]~', $path) === 1;
    }
}
