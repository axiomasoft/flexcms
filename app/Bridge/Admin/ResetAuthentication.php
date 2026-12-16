<?php

declare(strict_types=1);

namespace App\Bridge\Admin;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

final class ResetAuthentication
{
    public function handle(Request $request, Closure $next): mixed
    {
        $request->attributes->set('sites.http', true);
        $locale = app()->getLocale();
        $this->reset();
        try {
            return $next($request);
        } finally {
            app()->setLocale($locale);
            $this->reset();
            app()->forgetScopedInstances();
            $request->attributes->remove('sites.http');
        }
    }

    private function reset(): void
    {
        auth()->forgetGuards();
        app()->forgetInstance('auth.driver');
        Facade::clearResolvedInstance('auth.driver');
    }
}
