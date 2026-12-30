<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Topology;

use FlexCMS\Runtime\Enums\RuntimeTopology;

/**
 * Purely scalar compiled topology artifact projected to bootstrap/cache/flex-topology.php.
 */
final readonly class CompiledTopology
{
    /**
     * @param  array<string, string>  $routes  Exact operationId or `<module>.*` => `local` | `wire:<appSlug>`
     * @param  list<string>  $appSlugs
     * @param  list<string>  $allowInTransactionOperations
     */
    public function __construct(
        public RuntimeTopology $topology,
        public array $routes,
        public array $appSlugs = [],
        public array $allowInTransactionOperations = [],
    ) {}

    /** @return array{topology: string, appSlugs: list<string>, routes: array<string, string>, allowInTransactionOperations: list<string>} */
    public function toScalarArray(): array
    {
        return [
            'topology' => $this->topology->value,
            'appSlugs' => $this->appSlugs,
            'routes' => $this->routes,
            'allowInTransactionOperations' => $this->allowInTransactionOperations,
        ];
    }

    public function toPhpSource(): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($this->toScalarArray(), true).";\n";
    }
}
