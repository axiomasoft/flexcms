<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use Closure;
use FlexCMS\Forms\Internal\FormScope;
use FlexCMS\Publication\Contracts\PublicBlockPresenter;
use FlexCMS\Publication\Data\PageView;
use FlexCMS\Render\Data\BlockPresentation;
use Illuminate\Routing\Pipeline;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

final class PresentForm implements PublicBlockPresenter
{
    /** @param Closure(): Response $next */
    public function respond(object $site, PageView $page, Closure $next): Response
    {
        if ($page->status === 200 && ($page->owner === null || $page->owner === 'cms.content')) {
            foreach ($page->presentations as $block) {
                if ($block->blockKey === 'forms.contact') {
                    // Use the host's complete browser protection only for a resolved form.
                    // Ordinary public reads never start a session or resolve the encrypter.
                    $response = (new Pipeline(app()))->send(request())
                        ->through(app('router')->resolveMiddleware(['web']))
                        ->then(static fn (): Response => $next());
                    if (! $response instanceof Response) {
                        throw new \UnexpectedValueException('forms.invalid_response');
                    }

                    return $response;
                }
            }
        }

        return $next();
    }

    public function present(object $site, PageView $page): array
    {
        $scope = FormScope::from($site);
        $result = [];
        foreach ($page->presentations as $block) {
            if ($block->blockKey !== 'forms.contact' || ! function_exists('request') || ! request()->hasSession() || auth()->guard()->check()) {
                $result[] = $block;

                continue;
            }
            $session = request()->session();
            if (! $session->has('forms.sender')) {
                $session->put('forms.sender', bin2hex(random_bytes(32)));
            }
            $sender = $session->get('forms.sender');
            if (! is_string($sender)) {
                $result[] = $block;

                continue;
            }
            $permit = [
                'installation' => $scope->installationId,
                'site' => $scope->siteId,
                'epoch' => $scope->restoreEpoch,
                'page' => $page->nodeId,
                'locale' => $page->locale,
                'generation' => $page->generation,
                'revision' => $page->revision,
                'form' => $block->instanceId,
                'sender' => hash('sha256', $sender),
                'key' => bin2hex(random_bytes(32)),
                'expires' => time() + 1800,
            ];
            $token = rtrim(strtr(base64_encode(Crypt::encryptString(json_encode($permit, JSON_THROW_ON_ERROR))), '+/', '-_'), '=');
            $result[] = new BlockPresentation(
                $block->instanceId,
                $block->blockKey,
                $block->variant,
                $block->slot,
                (object) [...get_object_vars($block->viewData), 'action' => '/forms/contact/'.$token, 'csrf' => $session->token()],
            );
        }

        return $result;
    }
}
