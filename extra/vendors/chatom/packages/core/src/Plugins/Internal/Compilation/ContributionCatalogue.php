<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Messages\Contracts\MessageViewContributor;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\Data\CommandDefinition;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\Data\MessageContributorDefinition;
use Chatom\Plugins\Data\PrunerDefinition;
use Chatom\Plugins\Data\PurgeMemberDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\Data\SpaceDefinition;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RebuilderDefinition;
use Chatom\Retention\Contracts\RetentionPruner;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Spaces\ChatSpaceProvider;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigSection;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Contracts\HealthCheck as PackmanHealthCheck;

/** Closed identity catalogue; family compilers retain their own type and semantic validation. */
#[Internal]
final class ContributionCatalogue
{
    /** @return list<string> */
    public static function coreCommands(): array
    {
        /** @var array{extra: array{chatom: array{owns: array{commands: list<string>}}}} $manifest */
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        return $manifest['extra']['chatom']['owns']['commands'];
    }

    public const array DEFINITIONS = [
        'config' => [ConfigSectionDefinition::class, 'key', 'config section'],
        'schema' => [SchemaDefinition::class, 'id', 'schema id'],
        'commands' => [CommandDefinition::class, 'name', 'command name'],
        'spaces' => [SpaceDefinition::class, 'id', 'space id'],
        'rebuilders' => [RebuilderDefinition::class, 'projection', 'projection'],
        'healthChecks' => [HealthCheckDefinition::class, 'code', 'health slice'],
        'pruners' => [PrunerDefinition::class, 'key', 'pruner key'],
        'purgeMembers' => [PurgeMemberDefinition::class, 'key', 'purge member'],
        'outboxConsumers' => [OutboxConsumerDefinition::class, 'key', 'outbox consumer'],
        'messageContributors' => [MessageContributorDefinition::class, 'key', 'message contributor key'],
    ];

    public const array TYPES = [
        'config' => ConfigSection::class,
        'schema' => SchemaComponent::class,
        'commands' => Command::class,
        'spaces' => ChatSpaceProvider::class,
        'rebuilders' => ProjectionRebuilder::class,
        'healthChecks' => HealthCheck::class,
        'pruners' => RetentionPruner::class,
        'purgeMembers' => MessagePurgeMember::class,
        'outboxConsumers' => OutboxConsumer::class,
        'messageContributors' => MessageViewContributor::class,
    ];

    public static function matchesType(string $slot, string $class): bool
    {
        if ($slot === 'healthChecks') {
            return is_a($class, HealthCheck::class, true)
                || is_a($class, PackmanHealthCheck::class, true)
                || is_a($class, DoctorCheck::class, true);
        }

        return isset(self::TYPES[$slot]) && is_a($class, self::TYPES[$slot], true);
    }

    public const array CORE_HEALTH = ['DOC-CONFIG', 'DOC-CONNECT', 'DOC-SCHEMA', 'DOC-INDEX', 'DOC-DRIFT', 'DOC-WORKER', 'DOC-RELAY', 'DOC-PUSH'];

    /** Logical key, cardinality, ordering, availability. Every slot uses registrar owner and DefinitionsCodec. */
    public const array SLOTS = [
        'config' => ['key', 'one', 'owner/key', 'none'],
        'schema' => ['id', 'one', 'core then owner/key; schema dependencies', 'none'],
        'stages' => ['id', 'one', 'phase/before/after/id', 'requires capability'],
        'operations' => ['id', 'one', 'owner/key', 'none'],
        'channelTypes' => ['key', 'one', 'owner/key', 'none'],
        'channelActions' => ['enum value', 'one', 'owner/key', 'none'],
        'spaces' => ['id', 'one', 'owner/key', 'none'],
        'capabilities' => ['id', 'one', 'owner/key', 'availability only'],
        'drivers' => ['kind/name', 'one', 'owner/key', 'selected driver'],
        'routeGroups' => ['id and canonical file', 'one', 'owner/id', 'HTTP endpoint dependencies'],
        'commands' => ['name', 'one', 'owner/key', 'none'],
        'rebuilders' => ['projection', 'one', 'owner/key', 'none'],
        'healthChecks' => ['code', 'one', 'owner/key', 'none'],
        'pruners' => ['key', 'many unique', 'owner/key', 'none'],
        'purgeMembers' => ['key', 'many unique', 'owner/key', 'none'],
        'outboxConsumers' => ['key', 'many unique', 'owner/key', 'none'],
        'deliveries' => ['key/version', 'one handler with supported versions', 'owner/key', 'none'],
        'searchProjections' => ['destinationId', 'one', 'owner/key', 'none'],
        'auditSinks' => ['destinationId', 'one', 'owner/key', 'none'],
        'messageContributors' => ['key and output fields', 'many unique', 'owner/key', 'none'],
        'messageFiles' => ['message-files', 'zero or one globally', 'singleton', 'none'],
        'mediaProbes' => ['MediaKind', 'zero or one per kind', 'owner/key', 'none'],
        'spaceEntities' => ['model binding key; separate suffix namespace', 'one', 'owner/key', 'none'],
        'models' => ['model binding key', 'one', 'owner/key', 'none'],
        'agents' => ['actorType', 'one', 'owner/key', 'none'],
        'nodes' => ['slug; codec and upgrader versions', 'one', 'owner/key/version', 'child-state capability'],
        'eventFamilies' => ['family; wire key; full wire type', 'one', 'owner/key', 'none'],
        'eventSubscriptions' => ['key', 'one', 'owner/key', 'none'],
        'telemetryLabels' => ['label/value', 'one', 'owner/key/value', 'none'],
    ];
}
