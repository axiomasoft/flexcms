<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Projection value → rebuilder: core rebuilders plus those of the enabled plugins. It is also the list of projections
 * chatom:repair accepts and SIG-PROJ-DRIFT may label.
 */
#[Internal]
final class ProjectionRepairRegistry
{
    /**
     * @var array<string, ProjectionRebuilder>
     */
    private array $rebuilders = [];

    /**
     * @param  iterable<ProjectionRebuilder>  $rebuilders
     */
    public function __construct(iterable $rebuilders)
    {
        foreach ($rebuilders as $rebuilder) {
            $key = $rebuilder->projection()->value;

            if (isset($this->rebuilders[$key])) {
                throw new LogicException('PROJECTION_REBUILDER_KEY_DUPLICATE: '.$key);
            }
            $this->rebuilders[$key] = $rebuilder;
        }
    }

    public function get(Projection $projection): ?ProjectionRebuilder
    {
        return $this->rebuilders[$projection->value] ?? null;
    }

    /** The rebuilder for a projection value as typed on the command line or carried in a label. */
    public function find(string $value): ?ProjectionRebuilder
    {
        return $this->rebuilders[$value] ?? null;
    }

    /** @return list<string> the projection values with a rebuilder, sorted */
    public function values(): array
    {
        $values = array_keys($this->rebuilders);
        sort($values);

        return $values;
    }
}
