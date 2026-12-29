<?php

declare(strict_types=1);

namespace Chatom\Actors\Internal\Http\Middleware;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Http\Internal\Contract\HttpError;
use Closure;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the acting Actor for every protected chatom route and stashes it in
 * the `chatom_user` request attribute, where the controllers read it. Resolution
 * goes through the configured typed ActorProvider list or the default
 * EloquentUserProvider. On a protected route an unresolved actor is a hard 401 — the
 * access layer never falls through to a null sender.
 */
#[Internal]
final readonly class ResolveChatomUser
{
    public const string ATTRIBUTE = 'chatom_user';

    public function __construct(
        private ActorDirectory $actors,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $ref = $this->actors->authenticate($request);
        $actor = $ref instanceof ActorRef ? $this->actors->resolve($ref) : null;

        if (! $actor instanceof Actor) {
            return HttpError::json(ErrorCode::Unauthenticated, 'No chatom actor could be resolved for this request.');
        }

        $request->attributes->set(self::ATTRIBUTE, $actor);

        return $next($request);
    }
}
