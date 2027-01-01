<?php

declare(strict_types=1);

namespace Tests\Support\Topology;

use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Outbox\Writer\OutboxWriter;
use Flex\Wire\Client\WireTransportInterface;
use Flex\Wire\Server\AuthorizerInterface;
use Flex\Wire\Server\AuthzSnapshot;
use Flex\Wire\Server\EpochFenceReaderInterface;
use Flex\Wire\Server\PgAccessEpochFence;
use Flex\Wire\Server\WireActiveSession;
use Flex\Wire\Server\WireCall;
use Flex\Wire\Server\WireCommandStore;
use Flex\Wire\Server\WireKernel;
use Flex\Wire\WireError;
use Flex\Wire\WireOperation;
use Flex\Wire\WireProtocol;
use Flex\Wire\WireRequest;
use Flex\Wire\WireResponse;
use Flex\Wire\WireResult;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use LogicException;

/** Only the network hop is in process. The receiver verifies the signed request and owns its database. */
final readonly class WireReceiver implements AuthorizerInterface, EpochFenceReaderInterface, WireTransportInterface
{
    private WireKernel $kernel;

    public function __construct(
        WireProtocol $protocol,
        Connection $connection,
        WireCommandStore $store,
        ScopeContext $scope,
        private PgAccessEpochFence $fence,
        private OutboxWriter $writer,
        private EventPublisherInterface $publisher,
    ) {
        $this->kernel = new WireKernel($protocol, $connection, $store, $this, $this, static fn (): ScopeContext => $scope);
    }

    public static function install(Connection $owner, string $login, ScopeContext $scope): WireCommandStore
    {
        $store = new WireCommandStore('public', 'cms_wire_commands', false);
        $sql = $store->schemaSql('cell.account_id');
        /** @var literal-string $sql */
        $owner->unprepared($sql);
        $owner->statement('GRANT SELECT, INSERT, UPDATE, DELETE ON cms_wire_commands TO '.$login);

        // A host-owned grant can be revoked independently between admission and the SQL write.
        $owner->unprepared(<<<'SQL'
            CREATE SCHEMA access;
            CREATE TABLE access.grants (
                actor uuid NOT NULL, role_id uuid NOT NULL, policy_epoch bigint NOT NULL, PRIMARY KEY(actor, role_id)
            );
            CREATE FUNCTION access.verify_epoch_fence_v1(text, uuid, text, text, uuid, bigint, bigint, bigint)
            RETURNS boolean LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog AS $$
                SELECT EXISTS (
                    SELECT 1 FROM access.grants
                    WHERE actor = $2 AND role_id = $5 AND policy_epoch = $6
                      AND $1 = 'user' AND $3 = 'editor-session' AND $4 = 'web_session' AND $7 = 1 AND $8 = 1
                    FOR SHARE
                )
            $$;
            REVOKE ALL ON FUNCTION access.verify_epoch_fence_v1 FROM PUBLIC;
            SQL);
        $owner->statement('GRANT USAGE ON SCHEMA access TO '.$login);
        $owner->statement('GRANT EXECUTE ON FUNCTION access.verify_epoch_fence_v1 TO '.$login);
        $owner->table('access.grants')->insert(['actor' => $scope->actorId, 'role_id' => $scope->activeRoleId, 'policy_epoch' => 1]);

        return $store;
    }

    public function authorize(WireCall $call, ScopeContext $scope): AuthzSnapshot
    {
        $identity = $call->context;
        if ($identity->issuerCell !== 'issuer' || $scope->activeRoleSlug !== 'editor'
            || $identity->roleRevision !== 1 || $identity->policyEpoch !== 1
            || $identity->accessEpoch !== 1 || $identity->orgEpoch !== 1) {
            throw new WireError('invalid_authority', 403, 'Invalid editor grant.');
        }

        return new AuthzSnapshot(1, 1, 1, 1);
    }

    public function assertCurrent(ConnectionInterface $transaction, WireCall $call, AuthzSnapshot $snapshot): void
    {
        $this->fence->assertCurrent($transaction, $call->context, new WireActiveSession('editor-session', 'web_session'), $snapshot);
    }

    public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
    {
        if ($audienceCell !== 'receiver' || $timeoutMs < 1) {
            throw new LogicException('Invalid receiver or deadline.');
        }

        return $this->kernel->handle(
            $request,
            new WireOperation('cms.page.create_draft', 'POST', '/internal/v1/cms/pages', mutation: true),
            $this->queueDraft(...),
        );
    }

    private function queueDraft(WireCall $call, ConnectionInterface $tx, AuthzSnapshot $snapshot): WireResult
    {
        $identity = $call->context;
        $event = $this->writer->buildEnvelope(
            eventId: UuidV7::generate(),
            eventType: 'cms.draft.requested',
            producerCell: $identity->audienceCell,
            routingScope: 'intra_account',
            accountId: $identity->accountId,
            scopeId: $identity->scopeId,
            originScopeType: 'scope',
            originScopeId: (string) $identity->scopeId,
            actorType: 'human',
            actorId: $identity->actorId,
            activeRoleId: $identity->activeRoleId,
            orderingKey: $call->operationId,
            orderingSeq: 1,
            revision: 1,
            traceparent: $call->traceparent,
            payload: ['title' => $call->payload()->title, 'epoch' => $snapshot->policyEpoch],
        );
        $this->publisher->publish($tx, $event, ['editor']);

        return WireResult::applied((object) ['eventId' => $event->eventId], 202);
    }
}
