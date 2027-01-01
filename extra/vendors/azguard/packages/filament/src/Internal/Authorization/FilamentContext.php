<?php

declare(strict_types=1);

namespace AzGuard\Filament\Internal\Authorization;

use AzGuard\Contracts\Panels\PanelAccess;
use AzGuard\Contracts\Subjects\AzGuardSubject;
use AzGuard\Contracts\Subjects\SubjectResolver;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Facades\AzGuard;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Panels\Panel;
use AzGuard\Support\ModelKey;
use Closure;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel as FilamentPanel;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource as FilamentResource;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use Packman\Filament\Contracts\FilamentPanelPlugin;
use Throwable;
use UnitEnum;

/**
 * A Filament panel with the AzGuard plugin, as the authorization of its resources, pages and widgets sees it.
 *
 * @internal
 */
#[Internal]
final readonly class FilamentContext
{
    /**
     * @param  list<string>|null  $abilitiesOverride
     * @param  array{resources: list<string>, pages: list<string>, widgets: list<string>}|null  $excludeOverride
     */
    private function __construct(
        public FilamentPanel $panel,
        public FilamentPanelPlugin $plugin,
        private ?array $abilitiesOverride = null,
        private ?array $excludeOverride = null,
    ) {}

    /**
     * The current or serving Filament panel paired with an explicit `FilamentPanelPlugin` instance.
     */
    public static function forPlugin(FilamentPanelPlugin $plugin, bool $serving = false): ?self
    {
        if (! self::filament()) {
            return null;
        }

        $panel = $serving ? Filament::getCurrentPanel() : Filament::getCurrentOrDefaultPanel();

        return $panel instanceof FilamentPanel ? new self($panel, $plugin) : null;
    }

    /**
     * Resolves the AzGuard context for a Packman surface gate call, or null when the panel has no AzGuard binding
     * and must stay under Packman's own surface gate.
     *
     * Handles both Packman v0.1.2 (which prefers PackmanFilamentPlugin even when AzGuardPlugin is the enforced
     * plugin on the same panel) and newer Packman releases that pass AzGuardPlugin or a composite enforced plugin.
     */
    public static function forAzGuardSurface(FilamentPanelPlugin $plugin, bool $serving = false): ?self
    {
        if (! self::filament()) {
            return null;
        }

        $panel = $serving ? Filament::getCurrentPanel() : Filament::getCurrentOrDefaultPanel();

        if (! $panel instanceof FilamentPanel) {
            return null;
        }

        if ($plugin instanceof AzGuardPlugin) {
            return new self($panel, $plugin);
        }

        $azguard = $panel->hasPlugin(AzGuardPlugin::ID) ? $panel->getPlugin(AzGuardPlugin::ID) : null;

        if (! $azguard instanceof AzGuardPlugin) {
            return null;
        }

        $pluginEnforced = $plugin->isEnforced();
        $azguardEnforced = $azguard->isEnforced();

        if (! $pluginEnforced) {
            return new self($panel, $azguard);
        }

        if (! $azguardEnforced) {
            return null;
        }

        $pluginGuard = $plugin->getGuardPanel();

        if ($pluginGuard !== null) {
            try {
                $azguardGuard = $azguard->getGuardPanel();
            } catch (InvalidConfigurationException) {
                $azguardGuard = null;
            }

            if ($azguardGuard !== null && $pluginGuard !== $azguardGuard) {
                throw InvalidConfigurationException::failing(
                    'filament',
                    'The Filament panel "'.$panel->getId().'" has conflicting enforced guard panels: "'.$pluginGuard.'" and "'.$azguardGuard.'".',
                );
            }

            return new self($panel, $plugin);
        }

        $pluginExclude = $plugin->getExclude();
        $azguardExclude = $azguard->getExclude();

        return new self(
            $panel,
            $azguard,
            abilitiesOverride: array_values(array_unique([...$plugin->getAbilities(), ...$azguard->getAbilities()])),
            excludeOverride: [
                'resources' => array_values(array_intersect($pluginExclude['resources'], $azguardExclude['resources'])),
                'pages' => array_values(array_intersect($pluginExclude['pages'], $azguardExclude['pages'])),
                'widgets' => array_values(array_intersect($pluginExclude['widgets'], $azguardExclude['widgets'])),
            ],
        );
    }

    /**
     * The current Filament panel, or the default one outside a Filament request, when it has the plugin; null in an
     * application that has not booted Filament.
     */
    public static function current(): ?self
    {
        return self::filament() ? self::of(Filament::getCurrentOrDefaultPanel()) : null;
    }

    /**
     * The Filament panel that serves the request, when it has the plugin; never the default panel.
     */
    public static function serving(): ?self
    {
        return self::filament() ? self::of(Filament::getCurrentPanel()) : null;
    }

    public static function of(?FilamentPanel $panel): ?self
    {
        if (! $panel instanceof FilamentPanel || ! $panel->hasPlugin(AzGuardPlugin::ID)) {
            return null;
        }
        $plugin = $panel->getPlugin(AzGuardPlugin::ID);

        return $plugin instanceof AzGuardPlugin ? new self($panel, $plugin) : null;
    }

    public function enforced(): bool
    {
        return $this->plugin->isEnforced();
    }

    /**
     * @param  'resources'|'pages'|'widgets'  $surface
     */
    public function excludes(string $surface, string $class): bool
    {
        return in_array($class, ($this->excludeOverride ?? $this->plugin->getExclude())[$surface], true);
    }

    /**
     * @param  array<mixed>  $arguments
     */
    public function before(?object $user, string $ability, array $arguments = []): ?bool
    {
        $plugin = $this->panel->hasPlugin(AzGuardPlugin::ID) ? $this->panel->getPlugin(AzGuardPlugin::ID) : null;

        return FilamentGateAuthorizer::beforeForAbilities($this->enforced(), $this->abilitiesOverride ?? $this->plugin->getAbilities(), $ability, $arguments, $plugin instanceof AzGuardPlugin ? $plugin : null);
    }

    /**
     * @param  class-string<FilamentResource>  $resource
     *
     * @throws InvalidConfigurationException
     */
    public function resourceKey(string $resource, string|UnitEnum $action): string
    {
        return $this->keys()->resource($resource, FilamentSurfaceInspector::ability($action), $resource::getConfiguration($this->panel));
    }

    /**
     * @param  class-string<Page>  $page
     *
     * @throws InvalidConfigurationException
     */
    public function pageKey(string $page): string
    {
        $configuration = $page::getConfiguration($this->panel);

        return $this->keys()->page($page, $configuration === null ? null : ($configuration->getSlug() ?? $configuration->getKey()));
    }

    /**
     * @param  class-string<Widget>  $widget
     *
     * @throws InvalidConfigurationException
     */
    public function widgetKey(string $widget): string
    {
        return $this->keys()->widget($widget);
    }

    public function guardPanel(): string
    {
        return $this->plugin->getGuardPanel()
            ?? throw InvalidConfigurationException::failing('filament', 'The Filament panel "'.$this->panel->getId().'" has no guard panel configured.');
    }

    /**
     * @param  class-string<FilamentResource>  $resource
     * @param  Closure(): Response  $otherwise
     *
     * @throws InvalidConfigurationException when the slug of the resource is not a permission segment
     */
    public function authorizeResource(string $resource, string|UnitEnum $action, ?Model $record, Closure $otherwise): Response
    {
        return FilamentGateAuthorizer::authorizeResource($this, $resource, $action, $record, $otherwise);
    }

    /**
     * @param  class-string<Page>  $page
     * @param  Closure(): Response  $otherwise
     *
     * @throws InvalidConfigurationException when the slug of the page is not a permission segment
     */
    public function authorizePage(string $page, Closure $otherwise): Response
    {
        return FilamentGateAuthorizer::authorizePage($this, $page, $otherwise);
    }

    /**
     * @param  class-string<Widget>  $widget
     * @param  Closure(): Response  $otherwise
     *
     * @throws InvalidConfigurationException when the key of the widget is not a permission segment
     */
    public function authorizeWidget(string $widget, Closure $otherwise): Response
    {
        return FilamentGateAuthorizer::authorizeWidget($this, $widget, $otherwise);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<FilamentResource>  $resource
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     *
     * @throws VisibilityNotSupportedException when the guard panel cannot filter this query exactly
     */
    public function scopeVisibleQuery(string $resource, Builder $query): Builder
    {
        return FilamentGateAuthorizer::scopeVisibleQuery($this, $resource, $query);
    }

    /**
     * @param  array<mixed>  $arguments
     */
    public static function beforeForPlugin(FilamentPanelPlugin $plugin, ?object $user, string $ability, array $arguments = []): ?bool
    {
        return FilamentGateAuthorizer::beforeForAbilities($plugin->isEnforced(), $plugin->getAbilities(), $ability, $arguments, $plugin instanceof AzGuardPlugin ? $plugin : null);
    }

    public static function refused(string $code): Response
    {
        return FilamentGateAuthorizer::refused($code);
    }

    public function access(): PanelAccess
    {
        return AzGuard::panel($this->guardPanel());
    }

    /**
     * The user of the Filament panel as a subject of the guard panel; null when there is none, it holds no roles or the
     * guard panel does not accept it.
     */
    public function subject(PanelAccess $access): ?SubjectRef
    {
        $user = Filament::auth()->user();

        if (! $user instanceof Model || ! $user instanceof AzGuardSubject) {
            return null;
        }

        try {
            $subject = self::identity($access->definition(), $user);
        } catch (DefinitionException $error) {
            throw $error;
        } catch (Throwable) {
            return null;
        }

        return $access->definition()->accepts($subject) ? $subject : null;
    }

    /**
     * The subject a panel sees in a user: its own `subjectResolver()` decides, otherwise the morph alias and the key.
     *
     * @throws DefinitionException when the declared resolver is not a `SubjectResolver`
     */
    public static function identity(Panel $panel, Model $user): SubjectRef
    {
        $declared = $panel->subjectResolver();

        if ($declared === null) {
            return SubjectRef::of($user->getMorphClass(), ModelKey::of($user));
        }
        $resolver = is_string($declared) ? app($declared) : $declared;

        return $resolver instanceof SubjectResolver ? $resolver->resolve($user)
            : throw new DefinitionException('The subject resolver of panel "'.$panel->id().'" must implement '.SubjectResolver::class.'.');
    }

    /** The user as the actor of a panel: named like the subject where the panel accepts the user, as its change log does. */
    public static function actor(Panel $panel, Model $user): ActorRef
    {
        if ($panel->subjectResolver() !== null) {
            try {
                $subject = self::identity($panel, $user);
            } catch (DefinitionException $error) {
                throw $error;
            } catch (Throwable $error) {
                if (! $panel->accepts($user)) {
                    return ActorRef::of($user->getMorphClass(), ModelKey::of($user));
                }

                throw $error;
            }

            if ($panel->accepts($subject)) {
                return ActorRef::of($subject->type(), $subject->id());
            }

            if (! $panel->accepts($user)) {
                return ActorRef::of($user->getMorphClass(), ModelKey::of($user));
            }

            throw new DefinitionException('The subject resolved for panel "'.$panel->id().'" is not accepted by that panel.');
        }

        return ActorRef::of($user->getMorphClass(), ModelKey::of($user));
    }

    /**
     * The snake_case ability of an action of Filament: `viewAny` is `view_any`.
     */
    public static function ability(string|UnitEnum $action): string
    {
        return FilamentSurfaceInspector::ability($action);
    }

    /**
     * @return class-string<FilamentResource>|null
     */
    public static function resourceOf(mixed $component): ?string
    {
        return FilamentSurfaceInspector::resourceOf($component);
    }

    /**
     * @param  class-string<RelationManager>  $relationManager
     * @return class-string<FilamentResource>|null
     */
    public static function relationResource(string $relationManager): ?string
    {
        return FilamentSurfaceInspector::relationResource($relationManager);
    }

    /**
     * @return array{class-string<FilamentResource>, Model}|null
     */
    public static function ownerOf(mixed $component): ?array
    {
        return FilamentSurfaceInspector::ownerOf($component);
    }

    /**
     * @param  class-string  $manager
     *
     * @throws InvalidConfigurationException when the declared ability is not snake_case
     */
    public static function relationAbility(string $manager): string
    {
        return FilamentSurfaceInspector::relationAbility($manager);
    }

    /**
     * @param  class-string  $manager
     *
     * @throws InvalidConfigurationException
     */
    public static function declaredRelationAbility(string $manager): ?string
    {
        return FilamentSurfaceInspector::declaredRelationAbility($manager);
    }

    /**
     * @phpstan-assert-if-true class-string<FilamentResource> $resource
     */
    public static function authorizes(string $resource): bool
    {
        return FilamentSurfaceInspector::authorizes($resource);
    }

    private static function filament(): bool
    {
        return app()->bound('filament');
    }

    private function keys(): FilamentKeys
    {
        return $this->abilitiesOverride === null && $this->excludeOverride === null && $this->plugin instanceof AzGuardPlugin
            ? $this->plugin->keys($this->panel)
            : new FilamentKeys($this->panel, $this->abilitiesOverride ?? $this->plugin->getAbilities(), $this->excludeOverride ?? $this->plugin->getExclude());
    }
}
