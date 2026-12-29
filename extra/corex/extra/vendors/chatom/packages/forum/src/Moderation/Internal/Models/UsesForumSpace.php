<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Models;

use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

#[Internal]
trait UsesForumSpace
{
    public function getConnectionName(): ?string
    {
        return $this->forumSpace()?->connectionName() ?? parent::getConnectionName();
    }

    protected function chatomSpaceName(): string
    {
        return resolve(ForumSettings::class)->space;
    }

    protected function chatomIdStrategyKey(): string
    {
        return $this->forumSpace()?->idStrategyKey() ?? resolve(IdStrategySettings::class)->default->value;
    }

    private function forumSpace(): ?Space
    {
        if (! app()->bound(SpaceDefinitions::class)) {
            return null;
        }

        $registry = resolve(SpaceDefinitions::class);
        $id = resolve(ForumSettings::class)->space;

        return $registry->has(SpaceId::from($id)) ? $registry->get(SpaceId::from($id)) : null;
    }
}
