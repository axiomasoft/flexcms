<?php

declare(strict_types=1);

namespace Flex\Forms;

use Closure;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\PublicBlockPresenter;
use Flex\Publication\Data\PageView;
use Flex\Render\Data\BlockPresentation;
use Illuminate\Http\Request;
use Illuminate\Routing\Pipeline;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

final readonly class PresentForm implements PublicBlockPresenter
{
    public function __construct(
        private Request $request,
        private Pipeline $pipeline,
        private Router $router,
        private ContactPermits $permits,
    ) {}

    /** @param Closure(): Response $next */
    public function respond(ExecutionContext $site, PageView $page, Closure $next): Response
    {
        if ($page->status === 200 && ($page->owner === null || $page->owner === 'cms.content')) {
            foreach ($page->presentations as $block) {
                if ($block->blockKey === 'forms.contact') {
                    // Use the host's complete browser protection only for a resolved form.
                    // Ordinary public reads never start a session or resolve the encrypter.
                    $response = $this->pipeline->send($this->request)
                        ->through($this->router->resolveMiddleware(['web']))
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

    public function present(ExecutionContext $site, PageView $page): array
    {
        $result = [];
        foreach ($page->presentations as $block) {
            if ($block->blockKey !== 'forms.contact' || ! $this->request->hasSession() || $this->request->user() !== null) {
                $result[] = $block;

                continue;
            }
            $session = $this->request->session();
            if (! $session->has('forms.sender')) {
                $session->put('forms.sender', bin2hex(random_bytes(32)));
            }
            $sender = $session->get('forms.sender');
            if (! is_string($sender)) {
                $result[] = $block;

                continue;
            }
            $token = $this->permits->issue($site, $page, $block->instanceId, $sender);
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
