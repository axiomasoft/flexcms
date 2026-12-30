<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use Closure;
use FlexCMS\Access\GuestPrincipal;
use FlexCMS\Forms\Data\FormDefinition;
use FlexCMS\Forms\Exceptions\FormException;
use FlexCMS\Forms\Internal\FormScope;
use FlexCMS\Forms\Operations\SubmitFormOperation;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Operations\Invocation\Data\OperationContext;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Browser permit-based submission adapter delegating persistence and idempotency
 * to `SubmitFormOperation`.
 */
final class ReceiveSubmission
{
    public function __construct(
        private readonly ?SubmitFormOperation $submit = null,
        private readonly ?FormsRepository $forms = null,
    ) {}

    /**
     * @param  Closure(int): (string|false)  $readBody
     * @return array{receipt: string}
     */
    public function handle(object $site, string $token, int $bytes, Closure $readBody): array
    {
        if (! request()->hasSession()) {
            throw new FormException('forbidden', 403);
        }
        $scope = FormScope::from($site);
        $permit = $this->permit($scope, $token);
        app(PublishedForm::class)->assertCurrent($site, $permit);
        if ($bytes < 0 || $bytes > 16384) {
            throw new FormException('size', 413);
        }
        $appKey = config('app.key');
        $keyMaterial = is_string($appKey) ? $appKey : '';
        $limit = 'forms:'.hash_hmac('sha256', $scope->installationId.':'.$scope->siteId.':'.(request()->ip() ?? 'unknown'), $keyMaterial);
        if (RateLimiter::tooManyAttempts($limit, 10)) {
            throw new FormException('rate', 429);
        }
        RateLimiter::hit($limit, 60);
        $body = $readBody(16385);
        if (! is_string($body) || strlen($body) > 16384) {
            throw new FormException('size', 413);
        }

        parse_str($body, $input);
        $keys = array_keys($input);
        sort($keys);
        if ($keys !== ['_token', 'reply', 'text'] && $keys !== ['_hp', '_token', 'reply', 'text']) {
            throw new FormException('input', 422);
        }
        if (array_key_exists('_hp', $input) && (! is_string($input['_hp']) || trim($input['_hp']) !== '')) {
            throw new FormException('input', 422);
        }
        if (! is_string($input['_token']) || ! hash_equals(request()->session()->token(), $input['_token'])) {
            throw new FormException('csrf', 419);
        }
        if (! is_string($input['text']) || trim($input['text']) === '' || strlen($input['text']) > 4000
            || ! mb_check_encoding($input['text'], 'UTF-8') || str_contains($input['text'], "\0")
            || ! is_string($input['reply']) || strlen($input['reply']) > 254
            || filter_var($input['reply'], FILTER_VALIDATE_EMAIL) === false
            || ! $this->isAllowedReplyDomain($input['reply'])) {
            throw new FormException('input', 422);
        }

        if (app()->bound(ReleaseRepository::class)) {
            DB::transaction(function () use ($site, $permit): void {
                app(ReleaseRepository::class)->sharedLockHead($site);
                app(PublishedForm::class)->assertCurrent($site, $permit);
            });
        }

        $repo = $this->forms ?? new FormsRepository;
        $form = $repo->findFormByHandle($scope, $permit['form']);
        if (! $form instanceof FormDefinition) {
            $form = $repo->createForm($scope, $permit['form'], $permit['form'], [
                'fields' => [
                    'text' => ['type' => 'string', 'required' => true, 'maxLength' => 4000],
                    'reply' => ['type' => 'email', 'required' => true, 'maxLength' => 254],
                ],
            ]);
        }

        $op = $this->submit ?? new SubmitFormOperation($repo);
        $opCtx = OperationContext::full(
            principal: GuestPrincipal::instance(),
            scope: new ScopeDimension($scope->tenantId, 'site', $scope->siteId),
            locale: $scope->locale,
            channel: 'web',
        );

        $result = $op->handle(
            scope: $scope,
            opCtx: $opCtx,
            handle: $form->handle,
            payload: [
                'text' => $input['text'],
                'reply' => $input['reply'],
                ...array_key_exists('_hp', $input) ? ['_hp' => $input['_hp']] : [],
            ],
            idempotencyKey: $permit['key'],
            senderHash: $permit['sender'],
        );

        return ['receipt' => $result->submissionId];
    }

    private function isAllowedReplyDomain(string $email): bool
    {
        $allowed = config('flexcms.forms.allowed_reply_domains');
        if ($allowed === null || $allowed === []) {
            return true;
        }
        if (! is_array($allowed)) {
            return false;
        }
        $lower = strtolower($email);
        foreach ($allowed as $domain) {
            if (is_string($domain) && $domain !== '' && str_ends_with($lower, strtolower($domain))) {
                return true;
            }
        }

        return false;
    }

    /** @return array{generation: int, page: string, locale: string, revision: int, form: string, sender: string, key: string} */
    private function permit(FormScope $scope, string $token): array
    {
        if (strlen($token) > 4096) {
            throw new FormException('hidden', 404);
        }
        try {
            $value = base64_decode(strtr($token, '-_', '+/'), true);
            $permit = json_decode(Crypt::decryptString($value === false ? '' : $value), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new FormException('hidden', 404, previous: $e);
        }
        $sender = request()->session()->get('forms.sender');
        if (! is_array($permit)
            || ($permit['installation'] ?? null) !== $scope->installationId
            || ($permit['site'] ?? null) !== $scope->siteId
            || ($permit['epoch'] ?? null) !== $scope->restoreEpoch
            || ! is_string($sender)
            || ($permit['sender'] ?? null) !== hash('sha256', $sender)
            || ! is_int($permit['expires'] ?? null)
            || $permit['expires'] < time()
            || ! is_int($permit['generation'] ?? null)
            || ! is_string($permit['page'] ?? null)
            || ! is_string($permit['locale'] ?? null)
            || ! is_int($permit['revision'] ?? null)
            || ! is_string($permit['form'] ?? null)
            || ! is_string($permit['key'] ?? null)) {
            throw new FormException('hidden', 404);
        }

        return [
            'generation' => $permit['generation'],
            'page' => $permit['page'],
            'locale' => $permit['locale'],
            'revision' => $permit['revision'],
            'form' => $permit['form'],
            'sender' => $permit['sender'],
            'key' => $permit['key'],
        ];
    }
}
