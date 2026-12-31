<?php

declare(strict_types=1);

namespace Flex\Site\Http;

use Closure;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Site\Data\BindingMatch;
use Flex\Site\Data\SiteRef;
use Flex\Site\Exceptions\InvalidHostException;
use Flex\Site\Exceptions\MisdirectedHostException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Enums\IsolationMode;

/**
 * Resolves Host -> App -> Site and enters the site's {@see ExecutionContext}, or answers 421.
 *
 * The context stays bound after the pipeline returns: Livewire replays persistent middleware in a
 * pipeline of its own and only then runs the component. `ContextStateHolder` is reset at every
 * worker boundary, so it never outlives the request.
 */
final readonly class TrustHostsMiddleware
{
    public function __construct(
        private ResolveSite $resolver,
        private ConfiguredInstallation $installation,
        private ContextStateHolder $context,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $host = HostNormalizer::extractAndNormalizeHost($request);
            if (! $this->installation->isInstalled()) {
                throw new MisdirectedHostException('Installation context is unavailable.');
            }

            $match = $this->resolver->resolve(
                $this->installation->installationId,
                $host,
                $request->getPathInfo(),
                $this->installation->appId,
            );
        } catch (InvalidHostException $e) {
            return new JsonResponse([
                'error' => InvalidHostException::ERROR_CODE,
                'message' => $e->getMessage(),
            ], InvalidHostException::HTTP_STATUS);
        } catch (MisdirectedHostException $e) {
            return new JsonResponse([
                'error' => MisdirectedHostException::ERROR_CODE,
                'message' => $e->getMessage(),
            ], MisdirectedHostException::HTTP_STATUS);
        }

        $context = new ExecutionContext(
            installationId: $match->installationId,
            tenantId: $match->accountId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($match->accountId, 'site', $match->siteId),
            locale: $match->locale,
            channel: 'web',
            restoreEpoch: $this->installation->restoreEpoch,
            appId: $match->appId,
        );

        $this->context->bind($context);
        $request->attributes->set(BindingMatch::class, $match);
        $request->attributes->set(SiteRef::class, $match->siteRef());
        $request->attributes->set(ExecutionContext::class, $context);

        return $next($request);
    }
}
