<?php

declare(strict_types=1);

namespace FlexCMS\Site\Http;

use Closure;
use FlexCMS\Site\Data\BindingMatch;
use FlexCMS\Site\Data\SiteRef;
use FlexCMS\Site\Exceptions\InvalidHostException;
use FlexCMS\Site\Exceptions\MisdirectedHostException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class TrustHostsMiddleware
{
    public function __construct(
        private ResolveSite $resolver,
        private string $installationId = '',
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $host = HostNormalizer::extractAndNormalizeHost($request);
            $installationId = $this->installationId !== ''
                ? $this->installationId
                : (string) $request->attributes->get('installation_id', '');
            if ($installationId === '') {
                throw new MisdirectedHostException('Installation context is unavailable.');
            }
            $match = $this->resolver->resolve($installationId, $host, $request->getPathInfo());
        } catch (InvalidHostException $e) {
            return response()->json([
                'error' => InvalidHostException::ERROR_CODE,
                'message' => $e->getMessage(),
            ], InvalidHostException::HTTP_STATUS);
        } catch (MisdirectedHostException $e) {
            return response()->json([
                'error' => MisdirectedHostException::ERROR_CODE,
                'message' => $e->getMessage(),
            ], MisdirectedHostException::HTTP_STATUS);
        }

        $request->attributes->set(BindingMatch::class, $match);
        $request->attributes->set(SiteRef::class, $match->siteRef());

        return $next($request);
    }
}
