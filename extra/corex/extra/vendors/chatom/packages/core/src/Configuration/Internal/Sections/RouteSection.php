<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Data\RouteSettings;
use Chatom\Http\Enums\EndpointGroup;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class RouteSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.route';
    }

    public function settingsClass(): string
    {
        return RouteSettings::class;
    }

    public function compile(ConfigReader $config): RouteSettings
    {
        return new RouteSettings(
            prefix: $config->string('prefix', 'api/v1/chatom', pattern: '#^[A-Za-z0-9/_.-]+$#', doc: 'URL prefix for every chatom route.'),
            middleware: $config->stringList('middleware', ['api'], doc: 'Middleware applied to every chatom route before chatom.user.'),
            endpoints: array_map(
                EndpointGroup::from(...),
                array_values(array_unique($config->stringList('endpoints', [], array_column(EndpointGroup::cases(), 'value'), doc: 'Optional HTTP endpoint groups to expose: presence, typing, search. Their routes load only when listed. Rebuild route:cache after a change.'))),
            ),
            enabled: $config->bool('enabled', true, doc: 'Register core, plugin and optional endpoint REST routes. Env: CHATOM_ROUTES. Disable for GraphQL or CLI hosts; domain operations and commands stay available. Rebuild route:cache after a change.'),
            coreEnabled: $config->bool('core_enabled', true, doc: 'Expose core REST and optional core endpoints. Feature routes remain independent. Rebuild config, definitions and routes and restart workers after changes.'),
            disabledGroups: $config->stringList('disabled_groups', [], doc: 'Installed typed feature route group IDs to disable; disabled plugins remain valid catalog entries. Remove entries when uninstalling packages. Rebuild caches and restart workers.'),
        );
    }
}
