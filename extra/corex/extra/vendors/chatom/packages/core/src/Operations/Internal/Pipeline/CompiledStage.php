<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class CompiledStage
{
    /**
     * @param  class-string<Stage>  $handler
     * @param  list<string>  $channelTypes
     * @param  list<string>  $spaces
     * @param  string|null  $owner  plugin id of a contributed stage, when the plugin is known
     */
    public function __construct(
        public string $id,
        public Phase $phase,
        public string $handler,
        public Effects $effects,
        public ?string $requires,
        public array $channelTypes,
        public array $spaces,
        public bool $core,
        public ?string $owner = null,
    ) {}
}
