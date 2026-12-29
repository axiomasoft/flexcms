<?php

declare(strict_types=1);

namespace Chatom\Pins\Contracts;

use Chatom\Pins\Data\ListPins;
use Chatom\Pins\Data\PinMessage;
use Chatom\Pins\Data\PinView;
use Chatom\Pins\Data\UnpinMessage;
use Chatom\Support\Data\Page;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface Pins
{
    public function pin(PinMessage $command): PinView;

    public function unpin(UnpinMessage $command): void;

    /** @return Page<PinView> */
    public function list(ListPins $query): Page;
}
