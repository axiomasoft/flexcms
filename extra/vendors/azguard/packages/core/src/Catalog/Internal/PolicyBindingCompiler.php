<?php

declare(strict_types=1);

namespace AzGuard\Catalog\Internal;

use AzGuard\Contracts\Sources\ProvidesPolicies;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Changes\UnknownPermissionException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Definitions\DuplicatePolicyBindingException;
use AzGuard\Exceptions\Definitions\InvalidPolicyStructureException;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Panels\Panel;
use AzGuard\Policies\Internal\NativeGateBinding;
use AzGuard\Policies\Internal\PolicyAttributeReader;
use AzGuard\Policies\PolicyBinding;
use AzGuard\Sources\Internal\PanelSources;
use BackedEnum;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use Throwable;
use UnitEnum;

/**
 * @internal Compiles and validates PHP policy and native gate bindings contributed by a panel's sources.
 *
 * @phpstan-import-type Owner from PanelCatalog
 */
#[Internal]
final readonly class PolicyBindingCompiler
{
    public function __construct(private Container $container) {}

    /**
     * @return array<string, PolicyBinding> local permission name => normalized binding
     *
     * @throws UnknownPermissionException
     * @throws DuplicatePolicyBindingException
     * @throws InvalidPolicyStructureException
     * @throws InvalidSourceContributionException
     * @throws DefinitionException
     */
    public function compile(Panel $panel, PanelCatalog $catalog, PanelSources $sources): array
    {
        $panelId = $panel->id();
        $policyBindings = [];
        $boundBy = [];

        foreach ($sources->with(ProvidesPolicies::class) as ['source' => $source, 'origin' => $origin]) {
            $owner = ['source' => $source->id(), 'origin' => $origin];

            foreach (Narrow::iterable($source->policies($panel)) as $binding) {
                if (! $binding instanceof PolicyBinding) {
                    throw new InvalidSourceContributionException(
                        'Source "'.$source->id().'" of panel "'.$panelId.'" returned '.get_debug_type($binding)
                        .' from policies(); a source returns '.PolicyBinding::class.' objects.',
                    );
                }

                try {
                    $local = $binding->permission instanceof BackedEnum
                        ? $catalog->keyOf($binding->permission)->local()
                        : $catalog->get($binding->permission)->local;
                } catch (UnknownPermissionException $error) {
                    if ($binding->kind === 'gate') {
                        throw new DefinitionException('Native gate mapping requires a declared permission.', previous: $error);
                    }

                    throw $error;
                }

                $bound = $policyBindings[$local] ?? null;

                if ($bound !== null && ($bound->kind !== $binding->kind || $bound->policy !== $binding->policy
                    || $bound->ability !== $binding->ability || $bound->resourceModel !== $binding->resourceModel)) {
                    throw new DuplicatePolicyBindingException(
                        'Permission "'.$local.'" of panel "'.$panelId.'" is bound to '.($bound->policy ?? 'gate:'.$bound->ability).' by '.self::owner($boundBy[$local])
                        .' and to '.($binding->policy ?? 'gate:'.$binding->ability).' by '.self::owner($owner).': bind a permission to one policy.',
                    );
                }

                if ($binding->kind === 'gate') {
                    $catalog->assertExternalAbility($binding);

                    try {
                        $this->container->make(NativeGateBinding::class)->resolve($binding);
                    } catch (Throwable $error) {
                        throw new DefinitionException('Panel "'.$panelId.'" has an invalid native gate binding: '.$error->getMessage(), previous: $error);
                    }
                } else {
                    $method = self::bindingMethodFor($panelId, $binding);
                    $binding = PolicyBinding::for($binding->permission, $binding->policy ?? throw new DefinitionException('PHP binding has no policy.'), $method);
                }

                if ($bound === null) {
                    $policyBindings[$local] = $binding;
                    $boundBy[$local] = $owner;
                }
            }
        }

        foreach ($catalog->staticDefinitions() as $local => $definition) {
            if ($definition->authority === PermissionAuthority::Policy && ! isset($policyBindings[$local])) {
                throw new InvalidPolicyStructureException(
                    'Permission "'.$local.'" of panel "'.$panelId.'" is decided by its policy alone, but no policy is bound to it: '
                    .'add PolicyBinding::for(…) for it.',
                );
            }
        }

        return $policyBindings;
    }

    /**
     * Every source declares the same contract: exactly one public nonstatic method decides the action.
     *
     * @throws DefinitionException
     */
    private static function bindingMethodFor(string $panel, PolicyBinding $binding): string
    {
        $methods = [];
        $policy = $binding->policy ?? throw new DefinitionException('PHP binding has no policy class.');

        foreach (PolicyAttributeReader::decides($policy, ownOnly: false) as ['method' => $method, 'permission' => $declared]) {
            if (self::samePermission($declared, $binding->permission)) {
                $methods[$method] = true;
            }
        }

        if (count($methods) !== 1) {
            throw new DefinitionException(
                'Panel "'.$panel.'" binds '.self::permissionName($binding->permission).' to '.$binding->policy
                .', which has '.count($methods).' public nonstatic methods with #[Decides] for that permission: the policy needs exactly one.',
            );
        }

        $method = array_key_first($methods);

        if ($binding->method !== null && $binding->method !== $method) {
            throw new DefinitionException(
                'Panel "'.$panel.'" binds '.self::permissionName($binding->permission).' to '.$binding->policy.'::'.$binding->method
                .', but #[Decides] selects '.$method.': the explicit method must match the attributed method.',
            );
        }

        return $method;
    }

    private static function samePermission(UnitEnum|string $declared, BackedEnum|string $wanted): bool
    {
        if ($declared instanceof UnitEnum && $wanted instanceof UnitEnum) {
            return $declared === $wanted;
        }

        $left = $declared instanceof BackedEnum && is_string($declared->value) ? $declared->value : $declared;
        $right = $wanted instanceof BackedEnum && is_string($wanted->value) ? $wanted->value : $wanted;

        return is_string($left) && $left === $right;
    }

    private static function permissionName(BackedEnum|string $permission): string
    {
        return $permission instanceof UnitEnum ? $permission::class.'::'.$permission->name : '"'.$permission.'"';
    }

    /**
     * @param  Owner  $owner
     */
    private static function owner(array $owner): string
    {
        return 'source "'.$owner['source'].'"'.($owner['origin'] === 'provider' ? '' : ' ('.$owner['origin'].')');
    }
}
