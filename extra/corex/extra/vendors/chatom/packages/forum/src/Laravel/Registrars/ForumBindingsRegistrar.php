<?php

declare(strict_types=1);

namespace Chatom\Forum\Laravel\Registrars;

use Chatom\Forum\Contracts\ForumFeedReader;
use Chatom\Forum\Contracts\ForumSearch;
use Chatom\Forum\Contracts\ForumTopicReader;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Search\Internal\Services\ForumSearchReads;
use Chatom\Forum\Topics\Internal\Services\ForumTopicReads;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\SettingsLookup;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use UnexpectedValueException;

/** Registers runtime reader and schema-component factory bindings for Chatom forum. */
#[Internal('Package registrar invoked by ForumServiceProvider.')]
final class ForumBindingsRegistrar implements PackageRegistrar
{
    public function register(Application $app): void
    {
        // The schema component is built from the compiled sections (definitions compile before any container service).
        $app->bind(static function (Application $app, array $parameters): ForumSchemaComponent {
            $sections = $parameters['sections'] ?? null;

            if (! $sections instanceof SettingsLookup) {
                throw new UnexpectedValueException('Forum schema requires compiled settings.');
            }

            return new ForumSchemaComponent($sections->get(ForumSettings::class)->space);
        });
    }

    public function boot(Application $app): void
    {
        if ($app->make(PluginInspector::class)->facetsOf(ForumPlugin::ID) !== null) {
            $app->bind(ForumTopicReader::class, ForumTopicReads::class);
            $app->bind(ForumFeedReader::class, ForumTopicReads::class);
            $app->bind(ForumSearch::class, ForumSearchReads::class);
        }
    }
}
