<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Services;

use Chatom\Spaces\Contracts\Spaces;
use Chatom\Spaces\Data\FindSpace;
use Chatom\Spaces\Data\SpaceView;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Internal\Views\SpaceViewMapper;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SpacesApi implements Spaces
{
    public function __construct(
        private SpaceRegistry $spaces,
        private SpaceViewMapper $views,
    ) {}

    public function find(FindSpace $query): SpaceView
    {
        return $this->views->map($this->spaces->get($query->space->value));
    }

    public function default(): SpaceView
    {
        return $this->views->map($this->spaces->default());
    }

    public function all(): array
    {
        return array_map(
            $this->views->map(...),
            array_values($this->spaces->all()),
        );
    }
}
