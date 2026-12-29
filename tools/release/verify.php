<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use FlexCMS\Release\Support\ProfileBootPlan;

require __DIR__.'/InspectBoot.php';
$plan = ProfileBootPlan::fromVerifiedFile('bootstrap/plan.json');
$profile = getenv('PROFILE');
if ($profile === false) {
    throw new \RuntimeException('missing PROFILE');
}
$plan->assertProfile($profile);
foreach (['cold' => false, 'warm' => true] as $run => $cached) {
    /** @var array<string, mixed> $data */
    $data = readJson("reports/$run.json");
    $diff = (new InspectBoot)->handle($plan, new BootCapture($data));
    check($diff->errors === [], implode(', ', $diff->errors));
    check(($data['cached'] ?? null) === $cached, "cache $run");
    unset($data['cached']);
    if (isset($first)) {
        check($first === $data, 'cold/warm boot drift');
    }
    $first = $data;
    printf("%s %s loaded=%d deferred=%d modules=%d schema=%d\n", $plan->profile, $run,
        count(asArray($data['loaded'] ?? [])), count(asArray($data['bootDeferred'] ?? [])),
        count(asArray($data['modules'] ?? [])), count(asArray($data['schema'] ?? [])));
}
