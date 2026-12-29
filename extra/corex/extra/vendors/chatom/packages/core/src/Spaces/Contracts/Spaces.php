<?php

declare(strict_types=1);

namespace Chatom\Spaces\Contracts;

use Chatom\Spaces\Data\FindSpace;
use Chatom\Spaces\Data\SpaceView;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface Spaces
{
    public function find(FindSpace $query): SpaceView;

    public function default(): SpaceView;

    /** @return list<SpaceView> */
    public function all(): array;
}
