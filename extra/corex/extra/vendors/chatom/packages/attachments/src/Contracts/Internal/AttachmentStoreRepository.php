<?php

declare(strict_types=1);

namespace Chatom\Attachments\Contracts\Internal;

use Packman\Attributes\Internal;

/**
 * Store access to a message's attachment rows, resolved space-aware: the
 * concrete model and physical table come from the space's model/table map, so the
 * same contract serves the shared default schema and any per-space schema.
 *
 * It opens no transactions and dispatches no events — the write runs inside the
 * send pipeline's surrounding transaction, so the attachment rows commit together
 * with their message (or roll back with a rejected send, leaving no orphans).
 */
#[Internal]
interface AttachmentStoreRepository {}
