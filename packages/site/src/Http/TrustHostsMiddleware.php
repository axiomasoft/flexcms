<?php

declare(strict_types=1);

namespace FlexCMS\Site\Http;

use Closure;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Site\Data\BindingMatch;
use FlexCMS\Site\Data\SiteRef;
use FlexCMS\Site\Exceptions\InvalidHostException;
use FlexCMS\Site\Exceptions\MisdirectedHostException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Enums\IsolationMode;

final readonly class TrustHostsMiddleware
{
    public function __construct(
        private ResolveSite $resolver,
        private string $installationId = '',
        private string $restoreEpoch = '',
        private string $appId = '',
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
            if ($installationId === '' && function_exists('config') && app()->bound('config')) {
                $configured = config('flexcms.installation_id', '');
                if (is_string($configured)) {
                    $installationId = $configured;
                }
            }
            if ($installationId === '') {
                throw new MisdirectedHostException('Installation context is unavailable.');
            }

            // Host -> App -> Site resolution order (K03, ADR-001).
            $appId = $this->appId !== ''
                ? $this->appId
                : (string) $request->attributes->get('app_id', '');
            if ($appId === '' && function_exists('config') && app()->bound('config')) {
                $configuredApp = config('flexcms.app_id', '');
                if (is_string($configuredApp)) {
                    $appId = $configuredApp;
                }
            }

            $match = $this->resolver->resolve(
                $installationId,
                $host,
                $request->getPathInfo(),
                $appId !== '' ? $appId : null,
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

        $epoch = $this->restoreEpoch;
        if ($epoch === '' && function_exists('config') && app()->bound('config')) {
            $configuredEpoch = config('flexcms.restore_epoch', '');
            if (is_string($configuredEpoch)) {
                $epoch = $configuredEpoch;
            }
        }
        if (preg_match('/\A[0-9a-f]{64}\z/D', $epoch) !== 1) {
            $epoch = str_repeat('0', 64);
        }

        $resolvedAppId = $match->appId !== ''
            ? $match->appId
            : ExecutionContext::defaultAppIdForInstallation($match->installationId);

        $ctx = new ExecutionContext(
            installationId: $match->installationId,
            tenantId: $match->installationId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($match->installationId, 'site', $match->siteId),
            locale: $match->locale !== '' ? $match->locale : $match->defaultLocale,
            channel: 'web',
            restoreEpoch: $epoch,
            appId: $resolvedAppId,
        );

        $request->attributes->set(BindingMatch::class, $match);
        $request->attributes->set(SiteRef::class, $match->siteRef());
        $request->attributes->set(ExecutionContext::class, $ctx);
        if (function_exists('app')) {
            app()->instance(ExecutionContext::class, $ctx);
        }

        return $next($request);
    }
}
