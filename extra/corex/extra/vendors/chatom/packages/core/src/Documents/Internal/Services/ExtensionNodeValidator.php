<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\ContentRejection;
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Support\Internal\Values;
use Illuminate\Support\Facades\Validator;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Validates extension document nodes: shape (atom without content, ext/instanceId/version/fallbackText),
 * per-document instanceId uniqueness, NodeRegistry standing, edit-time unknown-node preservation,
 * and codec + payload rules validation.
 */
#[Internal]
final readonly class ExtensionNodeValidator
{
    /**
     * Upper bound for an extension node's `instanceId`, kept well under the
     * instance_id VARCHAR(255) column so an over-long id is turned away at the
     * write boundary (invisible on SQLite, a hard error on MySQL/Postgres) rather
     * than truncated, and the updateOrCreate(space, message_id, instance_id) key
     * surface stays tight.
     */
    private const int MAX_INSTANCE_ID_LENGTH = 128;

    /**
     * Charset an extension node's `instanceId` may use — an opaque slug-like token
     * (alphanumerics plus dot, underscore, hyphen). Anything else is rejected, so
     * the id is safe as a composite-key segment and a stable resolver lookup.
     */
    private const string INSTANCE_ID_PATTERN = '/^[A-Za-z0-9._-]+$/D';

    public function __construct(
        private ?NodeRegistry $nodes = null,
    ) {}

    /**
     * Validate an `extension` node: first its SHAPE (it is an atom — no `content`
     * array — and carries ext/instanceId/version/fallbackText), then its REGISTRY
     * standing. When a registry is present the slug MUST be registered
     * (extension_not_registered otherwise), and when the registered definition
     * declares a payload contract the node's `data` is hydrated and run through
     * the payload's rules() (extension_payload_invalid on the first failure).
     *
     * When no registry is present (a minimal/unit context) the node is accepted
     * as before — shape-only, slug-opaque — so the validator stays usable without
     * container wiring; in the app the singleton is always injected.
     *
     * @param  array<string, mixed>  $node
     */
    public function validate(array $node, DocumentWalkState $state): void
    {
        if (array_key_exists('content', $node)) {
            $this->reject(
                detail: 'content_not_allowed:extension',
                message: 'An inline [extension] node may not carry a content array.',
            );
        }

        /** @var array<string, mixed> $attrs */
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];

        $ext = $attrs['ext'] ?? null;

        if (! is_string($ext) || $ext === '') {
            $this->reject(detail: 'extension_missing_ext', message: 'An extension node requires attrs.ext.');
        }

        $instanceId = $attrs['instanceId'] ?? null;

        if (! is_string($instanceId) || $instanceId === '') {
            $this->reject(
                detail: 'extension_missing_instance_id',
                message: 'An extension node requires attrs.instanceId.',
            );
        }

        if (strlen($instanceId) > self::MAX_INSTANCE_ID_LENGTH || preg_match(self::INSTANCE_ID_PATTERN, $instanceId) !== 1) {
            $this->reject(
                detail: 'extension_invalid_instance_id',
                message: 'An extension node attrs.instanceId must be at most 128 chars of [A-Za-z0-9._-].',
            );
        }

        $this->rejectDuplicateInstanceId(instanceId: $instanceId, state: $state);

        $version = $attrs['version'] ?? null;

        if (! is_int($version)) {
            $this->reject(detail: 'extension_missing_version', message: 'An extension node requires an integer attrs.version.');
        }

        if (array_key_exists('data', $attrs) && ! $this->isJsonObject($attrs['data'])) {
            $this->reject(detail: 'extension_invalid_data', message: 'An extension node attrs.data must be an object.');
        }

        $fallbackText = $attrs['fallbackText'] ?? null;

        if (! is_string($fallbackText) || $fallbackText === '') {
            $this->reject(
                detail: 'extension_missing_fallback_text',
                message: 'An extension node requires a non-empty attrs.fallbackText.',
            );
        }

        if (array_key_exists('source', $attrs) && ! $this->isJsonObject($attrs['source'])) {
            $this->reject(detail: 'extension_invalid_source', message: 'An extension node attrs.source must be an object.');
        }

        $this->validateAgainstRegistry(slug: $ext, attrs: Values::record($attrs), state: $state);
    }

    /**
     * Decode the node's `data` through the definition's codec and run its rules() with a Laravel validator. Decoding
     * is guarded so a codec that throws on malformed input still surfaces a precise rejection.
     *
     * @param  array<string, mixed>  $attrs
     */
    public function validatePayload(NodeDefinition $definition, string $slug, array $attrs): void
    {
        assert($this->nodes instanceof NodeRegistry);
        /** @var array<string, mixed> $data */
        $data = is_array($attrs['data'] ?? null) ? $attrs['data'] : [];

        try {
            $payload = $this->nodes->decode($definition, $data);
            $rules = $payload?->rules() ?? [];
        } catch (NodePayloadException $exception) {
            $this->reject(
                detail: "extension_payload_invalid:{$slug}:{$exception->reason}",
                message: "Extension [{$slug}] payload is invalid: {$exception->getMessage()}",
            );
        } catch (Throwable $exception) {
            $this->reject(
                detail: "extension_payload_invalid:{$slug}:hydration_failed",
                message: "Extension [{$slug}] payload could not be hydrated: {$exception->getMessage()}.",
            );
        }

        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            $detail = (string) array_key_first($validator->errors()->toArray());

            $this->reject(
                detail: "extension_payload_invalid:{$slug}:{$detail}",
                message: "Extension [{$slug}] payload is invalid: {$validator->errors()->first()}",
            );
        }
    }

    /**
     * Reject a document carrying two extension nodes that share one instanceId. The set is built incrementally as the existing walk reaches each
     * extension node — at any depth, nested under a link or paragraph, since this
     * runs from validate() which both the block and inline paths call —
     * so no separate full pass is needed. A collision would silently collapse on
     * write (PersistExtensionNodeState' updateOrCreate is last-write-win on
     * (space, message_id, instance_id)) and emit two ResolvedExtension entries
     * carrying the same merged state on read — a real desync — so it is turned
     * away here at the write boundary, before persist.
     */
    private function rejectDuplicateInstanceId(string $instanceId, DocumentWalkState $state): void
    {
        if ($state->hasSeenInstanceId($instanceId)) {
            $this->reject(
                detail: 'extension_duplicate_instance_id',
                message: "Two extension nodes share instanceId [{$instanceId}] in one document.",
            );
        }

        $state->markInstanceIdSeen($instanceId);
    }

    /**
     * Gate an extension node against the registry. An unregistered slug is rejected on send and accepted on
     * edit only unchanged; a registered node must carry the current version on send (an edit accepts an older one, to
     * be upgraded), never a newer one. When the definition declares a payload the node's `data` is decoded and
     * validated. A null/empty registry means no registry context — accept as before (shape-only, slug-opaque).
     *
     * @param  array<string, mixed>  $attrs
     */
    private function validateAgainstRegistry(string $slug, array $attrs, DocumentWalkState $state): void
    {
        if (! $this->nodes instanceof NodeRegistry || $this->nodes->isEmpty()) {
            return;
        }

        if (! $this->nodes->has($slug)) {
            $this->validateUnknown(slug: $slug, attrs: Values::record($attrs), state: $state);

            return;
        }

        // has() proved the slug is registered, so get() cannot throw here.
        $definition = $this->nodes->get($slug);
        $version = Values::integer($attrs['version']);

        if ($version < 1 || $version > $definition->version) {
            $this->reject(
                detail: "extension_version_unsupported:{$slug}:{$version}",
                message: "Extension [{$slug}] version {$version} is not supported; the current version is {$definition->version}.",
            );
        }

        if ($version < $definition->version) {
            if (! $state->editing) {
                $this->reject(
                    detail: "extension_version_outdated:{$slug}:{$version}",
                    message: "Extension [{$slug}] version {$version} is outdated; send version {$definition->version}.",
                );
            }

            // Validated against the current version once the upgrade chain has run (validateEdit()).
            return;
        }

        if (! $this->nodes->hasPayload($definition)) {
            return;
        }

        $this->validatePayload(definition: $definition, slug: $slug, attrs: Values::record($attrs));
    }

    /**
     * An unknown (unregistered or disabled) node is opaque: a send is rejected; an edit may only carry it back exactly
     * as stored — same instanceId, identical attrs (key order aside, jsonb does not keep it).
     *
     * @param  array<string, mixed>  $attrs
     */
    private function validateUnknown(string $slug, array $attrs, DocumentWalkState $state): void
    {
        if (! $state->editing) {
            $this->reject(
                detail: "extension_not_registered:{$slug}",
                message: "Extension [{$slug}] is not registered.",
            );
        }

        $stored = $state->storedNode(Values::string($attrs['instanceId']));

        if ($stored === null || CanonicalJson::of($stored) !== CanonicalJson::of($attrs)) {
            $this->reject(
                detail: "extension_unknown_modified:{$slug}",
                message: "Extension [{$slug}] is not registered; an edit may only keep its stored node unchanged.",
            );
        }
    }

    /**
     * JSON objects decode to associative arrays. An empty array is `{}`. A non-empty list is a JSON array.
     */
    private function isJsonObject(mixed $value): bool
    {
        return is_array($value) && (! array_is_list($value) || $value === []);
    }

    private function reject(string $detail, string $message): never
    {
        throw new MessageRejectedException(reason: new ContentRejection($detail), message: $message);
    }
}
