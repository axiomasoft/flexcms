<?php

declare(strict_types=1);

namespace Flex\Forms;

use Flex\Forms\Data\ContactPermit;
use Flex\Forms\Exceptions\FormException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Kernel\Encoding\Base64Url;
use Flex\Publication\Data\PageView;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use JsonException;

final readonly class ContactPermits
{
    public function __construct(private StringEncrypter $encryption) {}

    public function issue(ExecutionContext $site, PageView $page, string $form, string $sender): string
    {
        if ($page->nodeId === null || $page->locale === null || $page->generation === null || $page->revision === null) {
            throw new FormException('form_changed', 409);
        }

        $payload = json_encode([
            'installation' => $site->installationId,
            'site' => $site->scope->scopeId,
            'epoch' => $site->restoreEpoch,
            'page' => $page->nodeId,
            'locale' => $page->locale,
            'generation' => $page->generation,
            'revision' => $page->revision,
            'form' => $form,
            'sender' => hash('sha256', $sender),
            'key' => bin2hex(random_bytes(32)),
            'expires' => time() + 1800,
        ], JSON_THROW_ON_ERROR);

        return Base64Url::encode($this->encryption->encryptString($payload));
    }

    public function verify(ExecutionContext $scope, string $token, string $sender): ContactPermit
    {
        if ($sender === '' || strlen($token) > 4096) {
            throw new FormException('hidden', 404);
        }

        try {
            $encrypted = Base64Url::decode($token);
            $permit = json_decode($this->encryption->decryptString($encrypted ?? ''), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException $error) {
            throw new FormException('hidden', 404, previous: $error);
        }

        if (! is_array($permit)
            || ($permit['installation'] ?? null) !== $scope->installationId
            || ($permit['site'] ?? null) !== $scope->scope->scopeId
            || ($permit['epoch'] ?? null) !== $scope->restoreEpoch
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

        return new ContactPermit(
            generation: $permit['generation'],
            page: $permit['page'],
            locale: $permit['locale'],
            revision: $permit['revision'],
            form: $permit['form'],
            sender: $permit['sender'],
            key: $permit['key'],
        );
    }
}
