<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use AzGuard\Kernel\Identity\SubjectRef;
use FlexCMS\Sites\Auth\SiteUser;

final readonly class Viewer
{
    private function __construct(private ViewerKind $kind, private ?string $id, public ?int $version) {}

    public static function guest(): self
    {
        return new self(ViewerKind::Guest, null, null);
    }

    public static function authenticated(SiteScope $scope): self
    {
        $user = SiteUser::fromGuard();
        if (! $user instanceof SiteUser || ! $user->scope->equals($scope)) {
            throw new Denied('membership');
        }

        return new self(app()->bound(Queue\SiteJobPayload::class) ? ViewerKind::Job : ViewerKind::Staff, $user->principalId(), $user->version);
    }

    public function equals(self $other): bool
    {
        return $this->kind === $other->kind
            && $this->id === $other->id
            && $this->version === $other->version;
    }

    public function kind(): ViewerKind
    {
        return $this->kind;
    }

    public function subject(): ?SubjectRef
    {
        return $this->id === null ? null : SubjectRef::of('user', $this->id);
    }
}
