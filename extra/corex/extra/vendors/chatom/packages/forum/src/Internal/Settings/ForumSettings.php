<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Settings;

use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ForumSettings
{
    /**
     * @param  list<string>  $forumModes
     * @param  array<string, class-string<Model>>  $models  entity => host model added to the forum space
     * @param  array<string, bool>  $features  feature => on/off over the forum space defaults
     */
    public function __construct(
        public string $space,
        public ?string $connection,
        public string $channelType,
        public string $creatorRole,
        public array $forumModes,
        public string $forumMode,
        public array $models = [],
        public array $features = [],
    ) {}
}
