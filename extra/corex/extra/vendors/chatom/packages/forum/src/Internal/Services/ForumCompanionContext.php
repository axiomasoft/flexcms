<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Services;

use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Chatom\Forum\Exceptions\ForumSpaceMisconfiguredException;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/**
 * Forum sidecar tables are one physical set per connection, bound to the
 * configured forum space (DATA-SPACE). A second dedicated space that claims
 * the same companion table name on that connection fails before a write.
 * Distinct connections may reuse the name.
 */
#[Internal]
final readonly class ForumCompanionContext
{
    private const string DEFAULT_TOPICS_TABLE = 'chatom_forum_topics';

    public function __construct(private ?SpaceDefinitions $registry = null) {}

    public function space(): Space
    {
        return ($this->registry ?? resolve(SpaceDefinitions::class))->get(SpaceId::from(resolve(ForumSettings::class)->space));
    }

    /**
     * Runtime form (doctor, tests): the forum topic table is the one the topic model resolves from the live registry.
     *
     * @param  iterable<Space>  $spaces
     */
    public function assertSingleContext(iterable $spaces, ?string $forumSpaceId = null): void
    {
        $this->assertTable($spaces, $forumSpaceId ?? resolve(ForumSettings::class)->space, (new ForumTopic)->getTable());
    }

    /**
     * Compile form (FORUM_MULTIPLE_CONTEXTS, ForumSpaceProvider::validate): definitions are still being built, so no
     * model and no registry — the forum topic table is the forum space's own, the default the model falls back to when
     * the space is unknown.
     *
     * @param  array<string, Space>  $spaces
     */
    public function assertCompiled(array $spaces, string $forumSpaceId): void
    {
        try {
            $table = isset($spaces[$forumSpaceId]) ? $spaces[$forumSpaceId]->table('topics') : self::DEFAULT_TOPICS_TABLE;
        } catch (FrozenDefinitionException) {
            $table = self::DEFAULT_TOPICS_TABLE;
        }

        $this->assertTable($spaces, $forumSpaceId, $table);
    }

    /**
     * @param  iterable<Space>  $spaces
     */
    private function assertTable(iterable $spaces, string $forumSpaceId, string $topicsTable): void
    {
        $owners = [];

        foreach ($spaces as $space) {
            if ($space->aliasOfId() !== null) {
                continue;
            }

            $ownsCompanion = $space->getId() === $forumSpaceId
                || $this->claimsCompanionTable($space, $topicsTable);

            if (! $ownsCompanion) {
                continue;
            }

            $key = $space->connectionName().'|'.$topicsTable;

            if (isset($owners[$key])) {
                throw ForumSpaceMisconfiguredException::sharedCompanionTable(
                    spaceId: $space->getId(),
                    otherId: $owners[$key],
                    table: $topicsTable,
                );
            }

            $owners[$key] = $space->getId();
        }
    }

    private function claimsCompanionTable(Space $space, string $topicsTable): bool
    {
        try {
            return ($space->tableOverrides()['topics'] ?? null) === $topicsTable;
        } catch (FrozenDefinitionException) {
            return false;
        }
    }
}
