<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Spaces\Contracts\SpaceSelector;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Internal\Data\ScopeIdentity;
use Chatom\Spaces\Space;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;

/**
 * One space-resolution path for HTTP and PHP. Unknown space ids never
 * fall back to `default`. An omitted selector names the default space explicitly.
 */
#[Internal]
final readonly class ScopeResolver
{
    /** The tenant segment of a key built outside any tenant: never an empty segment. */
    public const string CENTRAL = 'central';

    public function __construct(
        private SpaceRegistry $spaces,
        private RuntimeDefinitions $definitions,
        private TenantContext $tenants,
    ) {}

    /**
     * Resolve a space id from an untrusted selector. Null/empty means the
     * compiled `default` space, not a missing lookup that silently substitutes.
     *
     * @throws UnknownSpaceException
     */
    public function requireSpace(?string $space): string
    {
        $id = ($space === null || $space === '') ? 'default' : $space;

        if (! $this->spaces->has($id)) {
            throw UnknownSpaceException::forMessage("Unknown chatom space [{$id}].");
        }

        return $id;
    }

    public function space(?string $space): Space
    {
        return $this->spaces->get($this->requireSpace($space));
    }

    /**
     * Storage owner declared by the model; an unknown name fails closed.
     *
     * @throws UnknownSpaceException
     */
    public function spaceIdFromModel(Model $model): string
    {
        $name = method_exists($model, 'chatomSpaceId') ? $model->chatomSpaceId() : 'default';

        if (! is_string($name) || $name === '') {
            $name = 'default';
        }

        return $this->requireSpace($name);
    }

    public function spaceFromModel(Model $model): Space
    {
        return $this->spaces->get($this->spaceIdFromModel($model));
    }

    /**
     * Untrusted HTTP selector, chosen by the bound SpaceSelector. Unknown ids throw before any model lookup.
     *
     * @throws UnknownSpaceException
     */
    public function fromRequest(Request $request): string
    {
        return $this->requireSpace(resolve(SpaceSelector::class)->select($request));
    }

    public function digest(): string
    {
        return $this->definitions->digest;
    }

    /**
     * A space id is one cache segment. Encode delimiters and the reserved encoding
     * prefix so a literal id cannot alias either another segment or an encoded id.
     */
    private function spaceSegment(string $spaceId): string
    {
        $space = $this->requireSpace($spaceId);

        if (! str_contains($space, ':') && ! str_starts_with($space, '~')) {
            return $space;
        }

        return '~'.rtrim(strtr(base64_encode($space), '+/', '-_'), '=');
    }

    /**
     * The current tenant as a key segment, `central` outside any tenant (asked anew on every call). Keys join their
     * parts with `:`, so a tenant that is itself `central` or holds a `:` is written `~` + base64url like any other
     * unsafe key, which no plain segment starts with: two tenants (or a tenant and the central context) never share a key.
     */
    public function tenantSegment(): string
    {
        $tenant = $this->tenants->current();

        if (! $tenant instanceof TenantKey) {
            return self::CENTRAL;
        }

        if ($tenant->value === self::CENTRAL || str_contains($tenant->value, ':')) {
            return '~'.rtrim(strtr(base64_encode($tenant->value), '+/', '-_'), '=');
        }

        return $tenant->segment();
    }

    /**
     * A distributed cache/lock/rate-limit key that cannot collide across tenant,
     * definition generation or space: `chatom:{ns}:{tenant|central}:{digest}:{space}:…`.
     */
    public function cacheKey(string $namespace, string $spaceId, string ...$parts): string
    {
        return implode(':', [
            'chatom',
            $namespace,
            $this->tenantSegment(),
            $this->digest(),
            $this->spaceSegment($spaceId),
            ...$parts,
        ]);
    }

    /**
     * A distributed key of one actor across the spaces of a tenant (an online heartbeat): `chatom:{ns}:{tenant|central}:{type}:{id}`.
     */
    public function actorKey(string $namespace, ActorRef $actor): string
    {
        return implode(':', ['chatom', $namespace, $this->tenantSegment(), (string) $actor]);
    }

    public function identity(string $spaceId, ActorRef $actorId, ?string $channelId = null, ?string $objectId = null): ScopeIdentity
    {
        return new ScopeIdentity(
            spaceId: $this->requireSpace($spaceId),
            actorId: (string) $actorId,
            definitionDigest: $this->digest(),
            channelId: $channelId,
            objectId: $objectId,
        );
    }
}
