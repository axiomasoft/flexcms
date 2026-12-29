<?php

declare(strict_types=1);

namespace Chatom\Plugins\Contracts;

use Chatom\Agents\Data\AgentDefinition;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigSection;

/** Read access to the retained compiled graph for package contract tests. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface GraphView
{
    /** @var list<string> */
    public array $order { get; }

    /** @var list<class-string<ConfigSection>> */
    public array $sections { get; }

    /** @var array<string, AgentDefinition> */
    public array $agents { get; }

    /** @var array<string, ?string> */
    public array $resourceRoots { get; }

    public function resourceRoot(string $owner): ?string;
}
