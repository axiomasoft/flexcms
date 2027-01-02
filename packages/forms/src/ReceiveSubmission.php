<?php

declare(strict_types=1);

namespace Flex\Forms;

use Closure;
use Flex\Access\GuestPrincipal;
use Flex\Forms\Data\ContactInput;
use Flex\Forms\Data\ContactPermit;
use Flex\Forms\Data\FormDefinition;
use Flex\Forms\Data\FormEntry;
use Flex\Forms\Data\FormsOptions;
use Flex\Forms\Data\NewForm;
use Flex\Forms\Data\SubmissionResult;
use Flex\Forms\Exceptions\FormException;
use Flex\Forms\Operations\SubmitFormOperation;
use Flex\Foundation\Config\Data\ApplicationOptions;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Operations\Invocation\Data\OperationContext;
use Illuminate\Http\Request;
use LogicException;

/** Authenticate the browser and the published form before accepting any submitted fields. */
final readonly class ReceiveSubmission
{
    private const int MAX_BODY_BYTES = 16_384;

    public function __construct(
        private SubmitFormOperation $submit,
        private FormsRepository $forms,
        private ContactPermits $permits,
        private PublishedForm $published,
        private Request $request,
        private FormsOptions $options,
        private ApplicationOptions $application,
        private SubmissionRateLimiter $limiter,
    ) {}

    /** @param Closure(int): (string|false) $readBody */
    public function handle(ExecutionContext $site, string $token, int $bytes, Closure $readBody): SubmissionResult
    {
        if (! $this->request->hasSession()) {
            throw new FormException('forbidden', 403);
        }
        $session = $this->request->session();
        $sender = $session->get('forms.sender');
        if (! is_string($sender)) {
            throw new FormException('hidden', 404);
        }
        $permit = $this->permits->verify($site, $token, $sender);
        $this->published->assertCurrent($site, $permit);
        if ($bytes < 0 || $bytes > self::MAX_BODY_BYTES) {
            throw new FormException('size', 413);
        }
        $key = $this->application->key;
        if ($key === null || $key === '') {
            throw new LogicException('Contact form submissions require an application key.');
        }
        $source = $site->installationId.':'.$site->scope->scopeId.':'.($this->request->ip() ?? 'unknown');
        if (! $this->limiter->allow('forms:'.hash_hmac('sha256', $source, $key))) {
            throw new FormException('rate', 429);
        }
        $body = $readBody(self::MAX_BODY_BYTES + 1);
        if (! is_string($body) || strlen($body) > self::MAX_BODY_BYTES) {
            throw new FormException('size', 413);
        }

        $input = ContactInput::parse($body, $session->token(), $this->options);
        $this->ensureDefinition($site, $permit);

        return $this->submit->handle(
            scope: $site,
            opCtx: OperationContext::full(
                principal: GuestPrincipal::instance(),
                scope: $site->scope,
                locale: $site->locale,
                channel: 'web',
            ),
            entry: new FormEntry(
                handle: $permit->form,
                payload: ['text' => $input->text, 'reply' => $input->reply],
                idempotencyKey: $permit->key,
                senderHash: $permit->sender,
            ),
            // Keep the release head locked until the submission and its outbox event commit.
            beforePersist: function () use ($site, $permit): void {
                $this->published->lockCurrent($site, $permit);
            },
        );
    }

    private function ensureDefinition(ExecutionContext $site, ContactPermit $permit): void
    {
        if ($this->forms->findFormByHandle($site, $permit->form) instanceof FormDefinition) {
            return;
        }

        $this->forms->connection()->transaction(function () use ($site, $permit): void {
            $this->published->lockCurrent($site, $permit);
            $this->forms->createForm($site, new NewForm(
                handle: $permit->form,
                title: $permit->form,
                schemaJson: [
                    'fields' => [
                        'text' => ['type' => 'string', 'required' => true, 'maxLength' => 4000],
                        'reply' => ['type' => 'email', 'required' => true, 'maxLength' => 254],
                    ],
                ],
            ));
        });
    }
}
