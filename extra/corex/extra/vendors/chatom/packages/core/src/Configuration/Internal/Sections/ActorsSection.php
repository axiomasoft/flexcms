<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Internal\Providers\EloquentUserProvider;
use Chatom\Configuration\Internal\Settings\ActorSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class ActorsSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.actors';
    }

    public function settingsClass(): string
    {
        return ActorSettings::class;
    }

    public function compile(ConfigReader $config): ActorSettings
    {
        $providers = $config->classList('providers', [EloquentUserProvider::class], ActorProvider::class, doc: 'ActorProvider classes, one per stable actor type.');
        $model = $config->nullableClassName('user_model', null, Model::class, doc: 'Model of the built-in user actor provider; null falls back to auth.providers.users.model.') ?? $config->context()->userModelFallback;
        $guard = $config->nullableString('guard', null, doc: 'Laravel auth guard used by the built-in user actor provider; null uses the default guard.');
        $includeDefaultUserProvider = $config->bool('include_default_user_provider', true, doc: 'Automatically append the built-in user actor provider when no configured provider handles the default user actor-kind.');

        if ($model === null) {
            $config->fail('user_model', 'must be set when auth.providers.users.model is not');
        }

        if ($model !== null && ! is_a($model, Model::class, true)) {
            $config->fail('user_model', 'must name a model class');
            $model = null;
        }

        $resolvedProviders = $providers === [] && $includeDefaultUserProvider
            ? [EloquentUserProvider::class]
            : $providers;

        return new ActorSettings(
            providers: $resolvedProviders,
            userModel: $model ?? User::class,
            guard: $guard,
            includeDefaultUserProvider: $includeDefaultUserProvider,
        );
    }
}
