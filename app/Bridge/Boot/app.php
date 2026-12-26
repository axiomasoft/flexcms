<?php
declare(strict_types=1);
namespace App\Bridge\Boot;

if (is_file(__DIR__.'/local-autoload.php')) {
    require_once __DIR__.'/local-autoload.php';
}
if (!class_exists(ProfileBootPlan::class, false)) {
    require_once __DIR__.'/ProfileBootPlan.php';
}
if (!class_exists(CapturedApplication::class, false)) {
    require_once __DIR__.'/CapturedApplication.php';
}
if (!class_exists(ProfileServiceProvider::class, false)) {
    require_once __DIR__.'/ProfileServiceProvider.php';
}
$plan = ProfileBootPlan::fromVerifiedFile(__DIR__.'/plan.json');
$plan->assertProfile((string)getenv('PROFILE'));
if ($plan->profile === 'store' && !class_exists(StorefrontServiceProvider::class, false)) {
    require_once __DIR__.'/StorefrontServiceProvider.php';
}
$app = CapturedApplication::configure(dirname(__DIR__))
    ->withMiddleware(static fn ($middleware) => $middleware->prepend(\App\Bridge\Admin\ResetAuthentication::class))
    ->withProviders([ProfileServiceProvider::class])
    ->withExceptions(static function () {})
    ->create();
$app->instance(ProfileBootPlan::class, $plan);
return $app;
