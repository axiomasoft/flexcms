<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use App\Bridge\Boot\ProfileBootPlan;

require __DIR__.'/InspectBoot.php';
$plan = ProfileBootPlan::fromVerifiedFile('bootstrap/plan.json');
$plan->assertProfile(getenv('PROFILE'));
foreach (['cold' => false, 'warm' => true] as $run => $cached) {
    $data = readJson("reports/$run.json");
    $diff = (new InspectBoot)->handle($plan, new BootCapture($data));
    check(! $diff->errors, implode(', ', $diff->errors));
    check($data['cached'] === $cached, "cache $run");
    unset($data['cached']);
    if (isset($first)) {
        check($first === $data, 'cold/warm boot drift');
    }
    $first = $data;
    printf("%s %s loaded=%d deferred=%d modules=%d schema=%d\n", $plan->profile, $run,
        count($data['loaded']), count($data['bootDeferred']), count($data['modules']), count($data['schema']));
}
