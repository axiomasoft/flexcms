<?php
declare(strict_types=1);
namespace FlexCMS\Release;

use App\Bridge\Boot\ProfileBootPlan;

require_once __DIR__.'/CompileProfile.php';

final readonly class BootCapture
{
    public function __construct(public array $facts) {}
}

final readonly class BootDiff
{
    public function __construct(public array $errors) {}
}

final class InspectBoot
{
    public function handle(ProfileBootPlan $plan, BootCapture $actual): BootDiff
    {
        $facts = $actual->facts;
        $expected = readJson(__DIR__.'/../../profiles/boot.json');
        $loaded = [...$expected['framework'], ...$plan->providers()];
        sort($loaded);
        $errors = [];
        foreach (array_diff($loaded, $facts['loaded']) as $class) {
            $errors[] = "missing $class";
        }
        foreach (array_diff($facts['loaded'], $loaded) as $class) {
            $by = array_column($facts['registrations'], 0, 1)[$class] ?? '?';
            $errors[] = "unexpected $class by $by";
        }
        $modules = array_keys($plan->modules());
        foreach ([
            'profile'=>$plan->profile, 'modules'=>$modules, 'discovery'=>$modules,
            'allowed'=>false, 'gate'=>$expected['gate'], 'lifecycle'=>$expected['lifecycle'],
            'plugins'=>$expected['plugins'], 'deferred'=>[],
            'schema'=>$expected[$plan->profile === 'store' ? 'store' : 'cms'],
        ] as $key => $value) {
            if (($facts[$key] ?? null) !== $value) {
                $errors[] = "unexpected $key";
            }
        }
        $trace = $plan->profile === 'store' ? 'storeTrace' : 'cmsTrace';
        if (hash('sha256', json_encode($facts['registrations'])) !== $expected[$trace]) {
            $errors[] = 'registration trace drift';
        }
        if (hash('sha256', json_encode($facts['bootDeferred'])) !== $expected['bootDeferred']) {
            $errors[] = 'unexpected deferred services';
        }
        $keys = $facts['configKeys'] ?? null;
        $commerce = $plan->profile === 'store' ? [
            'commerz', 'commerz-catalog', 'commerz-inventory', 'commerz-pricing',
            'commerz-sales', 'commerz-shipping', 'storefront',
        ] : [];
        if (!is_array($keys) || array_diff(['corex','corex-access','packman','modules'], $keys)
            || array_values(preg_grep('/^commerz\b|^storefront$/i', $keys)) !== $commerce) {
            $errors[] = 'unexpected configKeys';
        }
        unset($facts['configKeys']);
        if ($plan->profile !== 'store' && preg_match('~commerz|storefront~i', json_encode($facts))) {
            $errors[] = 'commerce outside store';
        }
        return new BootDiff($errors);
    }
}
