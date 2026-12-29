<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Sections;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Members\Enums\MemberRole;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;
use ReflectionClass;

#[Internal]
final class ForumSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-forum';
    }

    public function settingsClass(): string
    {
        return ForumSettings::class;
    }

    public function compile(ConfigReader $config): ForumSettings
    {
        $space = $config->string('space', 'forum', pattern: '/^[a-z][a-z0-9_]*$/', doc: 'Dedicated space the forum owns; must not be default.');

        if ($space === 'default') {
            $config->fail('space', 'must name a dedicated space, not "default"');
        }
        $connection = $config->nullableString('connection', doc: 'Database connection for forum tables; null follows database.default.');

        if ($connection !== null && ! in_array($connection, $config->context()->connections, true)) {
            $config->fail('connection', 'must name a configured connection');
        }
        $modes = $config->stringList('forum_modes', ['flat', 'flat_with_reply_refs'], ['flat', 'flat_with_reply_refs'], doc: 'Topic modes a client may choose.');

        if ($modes === []) {
            $config->fail('forum_modes', 'must not be empty');
        }

        $models = [];

        foreach ($config->stringMap('models', [], doc: 'Host models added to the forum space, keyed by entity (e.g. attachment => App\\Chatom\\Models\\ForumAttachment); scaffold them with chatom:make-space --entities-only.') as $entity => $class) {
            if (! class_exists($class) || ! is_a($class, Model::class, true)) {
                $config->fail("models.{$entity}", "models.{$entity} names unknown or non-model class [{$class}].");

                continue;
            }

            // A global model would read and write the default space's tables, not the forum's: the model must use
            // HasChatomSpace and declare this very space.
            if (! in_array(HasChatomSpace::class, class_uses_recursive($class), true)
                || (new ReflectionClass($class)->getDefaultProperties()['chatomSpace'] ?? '') !== $space) {
                $config->fail("models.{$entity}", "models.{$entity} [{$class}] must be a per-space model that uses HasChatomSpace and declares \$chatomSpace = '{$space}' (chatom:make-space {$space} --entities-only).");

                continue;
            }
            $models[$entity] = $class;
        }

        $features = [];

        foreach ($config->subtree('features', doc: 'Feature switches of the forum space over its defaults (reactions, threads, pins; attachments when a model is bound).') as $feature => $on) {
            $parsedOn = match (true) {
                is_bool($on) => $on,
                in_array($on, [1, '1', 'true'], true) => true,
                in_array($on, [0, '0', 'false'], true) => false,
                default => null,
            };

            if (! is_string($feature) || $feature === '' || $parsedOn === null) {
                $config->fail('features', 'must map feature names to booleans');

                continue;
            }
            $features[$feature] = $parsedOn;
        }

        return new ForumSettings(
            space: $space,
            connection: $connection,
            channelType: $config->string('channel_type', 'forum_topic', doc: 'Channel type the forum registers for topics.'),
            creatorRole: $config->oneOf('creator_role', 'member', array_column(MemberRole::cases(), 'value'), doc: 'Member role a topic author is seated with; the CreateTopic grant is checked against it.'),
            forumModes: $modes,
            forumMode: $config->oneOf('forum_mode', 'flat', $modes === [] ? ['flat'] : $modes, doc: 'Default mode of new topics.'),
            models: $models,
            features: $features,
        );
    }
}
