<?php

declare(strict_types=1);

namespace Flex\Operations\Testing;

use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RuntimeException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class NoteHandler
{
    public static int $calls = 0;

    /** @return array{title: string, id: string, actor: string, account: string, workspace: string|null} */
    public function handle(RequestContext $context, string $title = 'Note', string $id = 'new'): array
    {
        self::$calls++;

        match ($id) {
            'foreign' => throw new ModelNotFoundException('private table secret'),
            'conflict' => throw new ApiError(errorCode: OperationsErrorCode::Conflict, status: 409, message: 'Note already exists.'),
            'broken' => throw new RuntimeException('SQLSTATE secret_password private_table'),
            'hidden' => throw new AuthorizationException('secret hidden')->asNotFound(),
            'unauthorized' => throw new AuthorizationException('secret policy'),
            'unauthenticated' => throw new AuthenticationException('secret identity'),
            'invalid' => throw ValidationException::withMessages(['title' => ['Invalid title.']]),
            default => null,
        };

        return ['title' => $title, 'id' => $id,
            'actor' => $context->principal()->principalId(), 'account' => $context->tenant()->account->id,
            'workspace' => $context->tenant()->workspace?->id];
    }
}
