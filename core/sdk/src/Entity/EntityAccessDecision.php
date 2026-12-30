<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Entity;

use FlexCMS\Sdk\ValueObjects\UuidV7;
use InvalidArgumentException;

/**
 * One result of `entities.resolve_access_batch` (SDK contract).
 *
 * Anti-oracle invariant: a hidden decision (`visible === false`) carries no allowed actions, no
 * lifecycle state, no principal group URN and no ACL version, so callers cannot distinguish
 * "record does not exist" from "access denied".
 */
final readonly class EntityAccessDecision
{
    private const string ACTION_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/D';

    private const string LIFECYCLE_STATE_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/D';

    private const string PRINCIPAL_GROUP_URN_PATTERN = '/^urn:flex:[a-z][a-z0-9_]*(:[A-Za-z0-9_.*-]+)+$/D';

    /**
     * @param  list<string>  $allowedActions  Unique lowercase snake_case action codes (e.g. `view`, `attach_file`)
     *
     * @throws InvalidArgumentException when the decision is malformed or breaks the anti-oracle invariant
     */
    public function __construct(
        public EntityTypeKey $type,
        public UuidV7 $id,
        public bool $visible,
        public array $allowedActions,
        public ?int $aclVersion,
        public ?string $lifecycleState,
        public ?string $principalGroupUrn,
    ) {
        if (! $visible) {
            if ($allowedActions !== [] || $lifecycleState !== null || $principalGroupUrn !== null || $aclVersion !== null) {
                throw new InvalidArgumentException(
                    'EntityAccessDecision anti-oracle violation: a hidden decision must have no allowedActions, '
                    .'lifecycleState, principalGroupUrn or aclVersion.',
                );
            }

            return;
        }

        self::assertAllowedActions($allowedActions);

        if ($aclVersion !== null && $aclVersion < 0) {
            throw new InvalidArgumentException('EntityAccessDecision aclVersion must be null or >= 0.');
        }

        if ($lifecycleState !== null && preg_match(self::LIFECYCLE_STATE_PATTERN, $lifecycleState) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'EntityAccessDecision lifecycleState "%s" must be lowercase snake_case.',
                $lifecycleState,
            ));
        }

        if ($principalGroupUrn !== null && preg_match(self::PRINCIPAL_GROUP_URN_PATTERN, $principalGroupUrn) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'EntityAccessDecision principalGroupUrn "%s" must match urn:flex:<kind>:<segment>[:...] (CF-16).',
                $principalGroupUrn,
            ));
        }
    }

    /**
     * Indistinguishable "not found or forbidden" decision.
     */
    #[\NoDiscard]
    public static function hidden(EntityTypeKey $type, UuidV7 $id): self
    {
        return new self(
            type: $type,
            id: $id,
            visible: false,
            allowedActions: [],
            aclVersion: null,
            lifecycleState: null,
            principalGroupUrn: null,
        );
    }

    #[\NoDiscard]
    public function allows(string $action): bool
    {
        return $this->visible && in_array($action, $this->allowedActions, true);
    }

    /**
     * Runtime guard: list shape and element types are re-checked beyond static typing.
     *
     * @param  array<mixed>  $actions
     */
    private static function assertAllowedActions(array $actions): void
    {
        if (! array_is_list($actions)) {
            throw new InvalidArgumentException('EntityAccessDecision allowedActions must be a list.');
        }

        $seen = [];
        foreach ($actions as $action) {
            if (! is_string($action) || preg_match(self::ACTION_PATTERN, $action) !== 1) {
                throw new InvalidArgumentException('EntityAccessDecision allowedActions entries must be lowercase snake_case action codes.');
            }

            if (isset($seen[$action])) {
                throw new InvalidArgumentException(sprintf('EntityAccessDecision action "%s" is duplicated.', $action));
            }

            $seen[$action] = true;
        }
    }
}
