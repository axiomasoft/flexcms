<?php

declare(strict_types=1);
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Release\ModuleProbe\PickupModule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Compiler\ModuleCompilation;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Data\Lifecycle\ModuleActivationDecision;

$cwd = getcwd();
if ($cwd === false) {
    throw new RuntimeException('missing cwd');
}
require $cwd.'/vendor/autoload.php';
require __DIR__.'/module/PickupModule.php';
$app = require $cwd.'/bootstrap/app.php';
assert($app instanceof Application);
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing')) {
    throw new RuntimeException('P1 test process required');
}
$module = new PickupModule;
$name = $module->manifest()->composerName;
$compiled = $app->make(ModuleCompilation::class)->compile([$module->manifest()]);
// T01 compiles before an installation marker exists.
$scope = new TenantContext(new AccountRef('offline', 'offline', 'inactive', [], []), boxed: true);
$gate = $app->make(ModuleActivationGate::class);
$matrix = [$gate->check($scope, $name, 'standard')->allowed];
foreach ([true, false] as $grant) {
    $id = 'probe.policy.'.(int) $grant;
    $app->instance($id, new class($grant) implements ModuleActivationGate
    {
        public function __construct(private bool $grant) {}

        public function check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision
        {
            return $this->grant && $module === 'studio/pickup' && $edition === 'standard'
                ? ModuleActivationDecision::allow() : ModuleActivationDecision::deny('probe');
        }
    });
    $app->tag([$id], ModuleActivationGate::class);
    $matrix[] = $gate->check($scope, $name, 'standard')->allowed;
}
$before = Gate::allows(PickupModule::READ);
Gate::define(PickupModule::READ, static fn (?object $user = null): true => true);
echo json_encode(['gate' => $matrix, 'before' => $before, 'button' => $module->inspect()->getName(),
    'read' => $module->read(), 'fingerprint' => $compiled->fingerprint], JSON_THROW_ON_ERROR), "\n";
