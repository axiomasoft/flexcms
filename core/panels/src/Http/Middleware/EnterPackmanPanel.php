<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Http\Middleware;

use Closure;
use FlexCMS\Panels\Contracts\PanelRequestGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

final readonly class EnterPackmanPanel
{
    public const string ALIAS = 'packman.panel';

    public function __construct(
        private Container $container,
    ) {}

    /**
     * @param  Closure(Request): mixed  $next
     */
    public function handle(Request $request, Closure $next, string $panel = 'admin'): mixed
    {
        $request->attributes->set('packman.panel', $panel);

        if ($this->container->bound(AuthFactory::class)) {
            $auth = $this->container->make(AuthFactory::class);
            $user = $auth->guard('staff')->user() ?? $auth->guard()->user();
            if ($user instanceof Model) {
                $attributes = $user->getAttributes();
                $isActive = $attributes['is_active'] ?? true;
                $revokedAt = $attributes['revoked_at'] ?? null;
                if ($isActive === false || $revokedAt !== null) {
                    abort(403, 'forbidden');
                }
            }
        }

        if ($this->container->bound(PanelRequestGuard::class)) {
            $this->container->make(PanelRequestGuard::class)->check($request, $panel);
        }

        return $next($request);
    }
}
