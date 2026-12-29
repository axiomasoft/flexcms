<?php

declare(strict_types=1);

namespace Chatom\Documents\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The typed input contract for an extension node's `data` payload.
 * Every extension-node ships a `final readonly` payload implementing this — the
 * declarative JSON node is always the storage/wire shape, and this object is
 * how the write boundary hydrates and validates that shape.
 *
 * Mirrors the hand-rolled readonly DTO style: core stays illuminate/* only,
 * so a payload is a plain immutable object with a fromArray()/toArray() pair, no
 * spatie/laravel-data. The rules() method returns Laravel validation rules for
 * the node's `data` payload, run by the DocumentValidator at the write boundary
 * (extension_payload_invalid on failure) before the node is ever persisted.
 *
 * Per the Telegram lesson the ACTION contract (ExtensionHandler) is deliberately
 * SEPARATE from this payload shape: the payload describes content, the handler
 * describes interaction.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MessageNodePayload
{
    /**
     * Hydrate the payload from the decoded node `data` array. Implementations
     * should be lenient about absent optional keys and lean on rules() to gate
     * required shape — fromArray() builds the typed object, rules() rejects.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self;

    /**
     * The payload as a plain decoded array, ready to persist into the node attrs
     * (inline storage) or a child row (child_table storage).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array;

    /**
     * Laravel validation rules for the node's `data` payload, keyed by field. The
     * DocumentValidator runs these against the raw `data` array at the write
     * boundary and rejects the whole send on the first failure.
     *
     * @return array<string, mixed>
     */
    public function rules(): array;
}
