<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use Closure;
use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\DataScopeFactory;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Context\GuestWorkScope;
use FlexCMS\Sites\Contracts\SiteDirectory;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** The only writer of form messages and replay keys. No transport, audit payload, outbox or notification. */
final class ReceiveSubmission
{
    /**
     * @param  Closure(int): (string|false)  $readBody
     * @return array{receipt: string}
     */
    public function handle(SiteScope $site, string $token, int $bytes, Closure $readBody): array
    {
        app(Authorize::class)->handle($site, app(Viewer::class), new ActionRequest('forms', 'submit', []))->enforce();
        if (! request()->hasSession()) {
            throw new Denied;
        }
        $permit = $this->permit($site, $token);
        app(PublishedForm::class)->assertCurrent($site, $permit);
        if ($bytes < 0 || $bytes > 16384) {
            throw new Denied('size', 413);
        }
        $limit = 'forms:'.hash_hmac('sha256', $site->installationId.':'.$site->siteId.':'.request()->ip(), config('app.key'));
        if (RateLimiter::tooManyAttempts($limit, 10)) {
            throw new Denied('rate', 429);
        }
        RateLimiter::hit($limit, 60);
        $body = $readBody(16385);
        if (! is_string($body) || strlen($body) > 16384) {
            throw new Denied('size', 413);
        }

        return app(GuestWorkScope::class)->run(new GuestPrincipal($site, $permit['sender']), function () use ($site, $permit, $body) {
            try {
                $data = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());

                return DB::transaction(fn ($db) => app(WorkScopeRunner::class)->run($data, function () use ($site, $permit, $body, $data, $db): array {
                    app(CurrentWorkScope::class)->assert($data, $db);
                    // Same lock order as Publish. The site lock also serializes duplicate clicks and deletion.
                    app(SiteDirectory::class)->lockSiteExclusive($site, $db);
                    app(GenerationRepository::class)->sharedLockHead($site);
                    app(Authorize::class)->handle($site, app(Viewer::class), new ActionRequest('forms', 'submit', []))->enforce();
                    app(PublishedForm::class)->assertCurrent($site, $permit);
                    parse_str($body, $input);
                    $keys = array_keys($input);
                    sort($keys);
                    if ($keys !== ['_token', 'reply', 'text'] && $keys !== ['_hp', '_token', 'reply', 'text']) {
                        throw new Denied('input', 422);
                    }
                    if (array_key_exists('_hp', $input) && (! is_string($input['_hp']) || trim($input['_hp']) !== '')) {
                        throw new Denied('input', 422);
                    }
                    if (! is_string($input['_token'])
                        || ! hash_equals(request()->session()->token(), $input['_token'])) {
                        throw new Denied('csrf', 419);
                    }
                    if (! is_string($input['text']) || trim($input['text']) === '' || strlen($input['text']) > 4000
                        || ! mb_check_encoding($input['text'], 'UTF-8') || str_contains($input['text'], "\0")
                        || ! is_string($input['reply']) || strlen($input['reply']) > 254
                        || filter_var($input['reply'], FILTER_VALIDATE_EMAIL) === false
                        || ! $this->isAllowedReplyDomain($input['reply'])) {
                        throw new Denied('input', 422);
                    }
                    $hash = hash_hmac('sha256', json_encode([$input['text'], $input['reply']], JSON_THROW_ON_ERROR), config('app.key'));
                    $key = $site->key()->columns() + ['page_id' => $permit['page'], 'form_id' => $permit['form'],
                        'sender_hash' => $permit['sender'], 'operation_key' => $permit['key']];
                    $prior = DB::table('frm_submissions')->where($key)->first();
                    if ($prior !== null) {
                        if (! is_string($prior->input_hash ?? null) || ! hash_equals($prior->input_hash, $hash)) {
                            throw new Denied('replay_conflict', 409);
                        }
                        if ($prior->body === null) {
                            throw new Denied('deleted', 410);
                        }

                        return ['receipt' => is_string($prior->receipt ?? null) ? $prior->receipt : ''];
                    }
                    $receipt = (string) Str::uuid();
                    DB::table('frm_submissions')->insert($key + ['input_hash' => $hash, 'receipt' => $receipt,
                        'body' => $input['text'], 'reply' => $input['reply'], 'created_at' => now()]);
                    event(new Events\FormSubmissionReceived(
                        installationId: $site->installationId,
                        siteId: $site->siteId,
                        receipt: $receipt,
                        pageId: $permit['page'],
                        formId: $permit['form'],
                        submittedAt: gmdate(DATE_ATOM),
                    ));

                    return ['receipt' => $receipt];
                }));
            } catch (QueryException|\PDOException) {
                // A QueryException includes bound text/address. Never let the HTTP exception logger report it.
                throw new Denied('storage', 503);
            }
        });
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
    private function permit(SiteScope $site, string $token): array
    {
        if (strlen($token) > 4096) {
            throw new Denied('hidden', 404);
        }
        try {
            $value = base64_decode(strtr($token, '-_', '+/'), true);
            $permit = json_decode(Crypt::decryptString($value === false ? '' : $value), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new Denied('hidden', 404);
        }
        $sender = request()->session()->get('forms.sender');
        if (! is_array($permit) || ($permit['installation'] ?? null) !== $site->installationId
            || ($permit['site'] ?? null) !== $site->siteId || ($permit['epoch'] ?? null) !== $site->physical->restoreEpoch
            || ! is_string($sender) || ($permit['sender'] ?? null) !== hash('sha256', $sender)
            || ! is_int($permit['expires'] ?? null) || $permit['expires'] < time()
            || ! is_int($permit['generation'] ?? null)
            || ! is_string($permit['page'] ?? null)
            || ! is_string($permit['locale'] ?? null)
            || ! is_int($permit['revision'] ?? null)
            || ! is_string($permit['form'] ?? null)
            || ! is_string($permit['key'] ?? null)) {
            throw new Denied('hidden', 404);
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
