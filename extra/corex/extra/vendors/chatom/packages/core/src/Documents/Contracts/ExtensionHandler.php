<?php

declare(strict_types=1);

namespace Chatom\Documents\Contracts;

use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ExtensionHandler
{
    public function handle(NodeActionContext $context): ExtensionActionResult;

    public function projectAction(NodeActionReadContext $context): NodeActionProjection;
}
