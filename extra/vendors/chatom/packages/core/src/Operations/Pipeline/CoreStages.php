<?php

declare(strict_types=1);

namespace Chatom\Operations\Pipeline;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Stable core stage IDs for StageDefinition::after() and before(). An anchor must exist in the same operation and phase.
 * Final validation stages close their phase: contributions may run before them, never between or after them.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class CoreStages
{
    public const string ATTACH_NODES = 'core.attach-nodes';

    public const string CONTENT_FILTERS = 'core.content-filters';

    public const string DISPATCH_EVENTS = 'core.dispatch-events';

    public const string NOTIFY_OFFLINE = 'core.notify-offline';

    public const string PARSE_MENTIONS = 'core.parse-mentions';

    public const string PERSIST_MENTIONS = 'core.persist-mentions';

    public const string RATE_LIMIT = 'core.rate-limit';

    public const string REAUTHORIZE_DELETE = 'core.reauthorize-delete';

    public const string REAUTHORIZE_SENDER = 'core.reauthorize-sender';

    public const string RECORD_OUTBOX = 'core.record-outbox';

    public const string VALIDATE_CONTENT = 'core.validate-content';

    public const string VALIDATE_EDIT = 'core.validate-edit';

    public const string VALIDATE_FINAL_CONTENT = 'core.validate-final-content';

    public const string VALIDATE_FINAL_EDIT = 'core.validate-final-edit';

    public const string VALIDATE_FINAL_LENGTH = 'core.validate-final-length';

    public const string VALIDATE_FINAL_MENTIONS = 'core.validate-final-mentions';

    public const string VALIDATE_FINAL_REFERENCES = 'core.validate-final-references';

    public const string VALIDATE_REFERENCES = 'core.validate-references';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::ATTACH_NODES,
            self::CONTENT_FILTERS,
            self::DISPATCH_EVENTS,
            self::NOTIFY_OFFLINE,
            self::PARSE_MENTIONS,
            self::PERSIST_MENTIONS,
            self::RATE_LIMIT,
            self::REAUTHORIZE_DELETE,
            self::REAUTHORIZE_SENDER,
            self::RECORD_OUTBOX,
            self::VALIDATE_CONTENT,
            self::VALIDATE_EDIT,
            self::VALIDATE_FINAL_CONTENT,
            self::VALIDATE_FINAL_EDIT,
            self::VALIDATE_FINAL_LENGTH,
            self::VALIDATE_FINAL_MENTIONS,
            self::VALIDATE_FINAL_REFERENCES,
            self::VALIDATE_REFERENCES,
        ];
    }
}
