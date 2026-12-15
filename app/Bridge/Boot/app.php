<?php
declare(strict_types=1);
namespace App\Bridge\Boot;

require_once __DIR__.'/ProfileBootPlan.php';
require_once __DIR__.'/CapturedApplication.php';
require_once __DIR__.'/ProfileServiceProvider.php';
$plan = ProfileBootPlan::fromVerifiedFile(__DIR__.'/plan.json');
$plan->assertProfile((string)getenv('PROFILE'));
if ($plan->profile === 'store') {
    require_once __DIR__.'/StorefrontServiceProvider.php';
}
$app = CapturedApplication::configure(dirname(__DIR__))
    ->withProviders([ProfileServiceProvider::class])
    ->withExceptions(static function () {})
    ->create();
$app->instance(ProfileBootPlan::class, $plan);
return $app;
