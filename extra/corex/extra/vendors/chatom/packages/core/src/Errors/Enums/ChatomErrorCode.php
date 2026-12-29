<?php

declare(strict_types=1);

namespace Chatom\Errors\Enums;

use Chatom\Http\Internal\Contract\ErrorStatus;
use Packman\Attributes\Api;
use Packman\Errors\Contracts\ErrorCode as PackmanErrorCode;
use Packman\Errors\Enums\ErrorCategory as PackmanErrorCategory;

/**
 * Packman-registered error codes emitted by Chatom core (`chatom.<snake_case>`).
 *
 * Maps 1-to-1 with Chatom's wire {@see ErrorCode} enum so both Packman's runtime
 * problem registry and Chatom's RFC 9457 HTTP problem boundary agree on every code.
 */
#[Api(since: '1.0')]
enum ChatomErrorCode: string implements PackmanErrorCode
{
    case RequestFailed = 'chatom.request_failed';
    case RequestTooLarge = 'chatom.request_too_large';
    case ServiceUnavailable = 'chatom.service_unavailable';
    case NotFound = 'chatom.not_found';
    case MethodNotAllowed = 'chatom.method_not_allowed';
    case ActorNotFound = 'chatom.actor_not_found';
    case InvalidCommand = 'chatom.invalid_command';
    case UnknownActorType = 'chatom.unknown_actor_type';
    case UnknownEvent = 'chatom.unknown_event';
    case ActionNotAllowed = 'chatom.action_not_allowed';
    case CapabilityAbsent = 'chatom.capability_absent';
    case ChannelArchived = 'chatom.channel_archived';
    case ChannelNotFound = 'chatom.channel_not_found';
    case DirectChannelsUnsupported = 'chatom.direct_channels_unsupported';
    case DuplicateExtension = 'chatom.duplicate_extension';
    case ExtensionInstanceNotFound = 'chatom.extension_instance_not_found';
    case ExtensionNotInteractive = 'chatom.extension_not_interactive';
    case FingerprintMismatch = 'chatom.fingerprint_mismatch';
    case FingerprintVersion = 'chatom.fingerprint_version';
    case Frozen = 'chatom.frozen';
    case FrozenDefinition = 'chatom.frozen_definition';
    case FeatureUnavailable = 'chatom.feature_unavailable';
    case InternalError = 'chatom.internal_error';
    case InvalidChannelType = 'chatom.invalid_channel_type';
    case InvalidConfiguration = 'chatom.invalid_configuration';
    case InvalidExtensionDefinition = 'chatom.invalid_extension_definition';
    case InvalidIntent = 'chatom.invalid_intent';
    case InvalidPipeline = 'chatom.invalid_pipeline';
    case InvalidPlugin = 'chatom.invalid_plugin';
    case InvalidPluginGraph = 'chatom.invalid_plugin_graph';
    case InvalidSchema = 'chatom.invalid_schema';
    case PipelineViolation = 'chatom.pipeline_violation';
    case MessageNotFound = 'chatom.message_not_found';
    case MessageRejected = 'chatom.message_rejected';
    case MixedConnection = 'chatom.mixed_connection';
    case NotAMember = 'chatom.not_a_member';
    case RateLimitExceeded = 'chatom.rate_limit_exceeded';
    case RepairRefused = 'chatom.repair_refused';
    case RepairScanUnsupported = 'chatom.repair_scan_unsupported';
    case ReactionNotAllowed = 'chatom.reaction_not_allowed';
    case ReceiptContention = 'chatom.receipt_contention';
    case ReceiptIsolation = 'chatom.receipt_isolation';
    case ReceiptIntent = 'chatom.receipt_intent';
    case SchemaConflict = 'chatom.schema_conflict';
    case SharedStorage = 'chatom.shared_storage';
    case SpaceDefinitionDrift = 'chatom.space_definition_drift';
    case StaleRevision = 'chatom.stale_revision';
    case StaleScope = 'chatom.stale_scope';
    case StorageDriverUnavailable = 'chatom.storage_driver_unavailable';
    case Unauthorized = 'chatom.unauthorized';
    case Unauthenticated = 'chatom.unauthenticated';
    case UnknownExtension = 'chatom.unknown_extension';
    case UnknownSpace = 'chatom.unknown_space';
    case UnknownSpaceConnection = 'chatom.unknown_space_connection';
    case ValidationFailed = 'chatom.validation_failed';

    public function value(): string
    {
        return $this->value;
    }

    public function wire(): string
    {
        return substr($this->value, 7);
    }

    public static function tryFromWire(string $wire): ?self
    {
        return self::tryFrom('chatom.'.$wire);
    }

    public static function fromChatom(ErrorCode $code): self
    {
        return self::from('chatom.'.$code->value);
    }

    public function toChatom(): ErrorCode
    {
        return ErrorCode::from($this->wire());
    }

    public function category(): PackmanErrorCategory
    {
        return self::mapCategory($this->toChatom()->category());
    }

    public function httpStatus(): int
    {
        return ErrorStatus::http($this->toChatom()->category());
    }

    public function retryable(): bool
    {
        return match ($this) {
            self::ServiceUnavailable,
            self::RateLimitExceeded,
            self::ReceiptContention,
            self::StorageDriverUnavailable => true,
            default => false,
        };
    }

    public function title(): string
    {
        return ucfirst(str_replace('_', ' ', $this->wire()));
    }

    public static function mapCategory(ErrorCategory $category): PackmanErrorCategory
    {
        return match ($category) {
            ErrorCategory::Unauthenticated => PackmanErrorCategory::Authentication,
            ErrorCategory::Forbidden => PackmanErrorCategory::Authorization,
            ErrorCategory::Invalid,
            ErrorCategory::TooLarge,
            ErrorCategory::MethodNotAllowed,
            ErrorCategory::PreconditionFailed => PackmanErrorCategory::Validation,
            ErrorCategory::NotFound => PackmanErrorCategory::NotFound,
            ErrorCategory::Conflict => PackmanErrorCategory::Conflict,
            ErrorCategory::RateLimited => PackmanErrorCategory::RateLimit,
            ErrorCategory::Unavailable => PackmanErrorCategory::Unavailable,
            ErrorCategory::NotImplemented,
            ErrorCategory::Internal => PackmanErrorCategory::Internal,
        };
    }
}
