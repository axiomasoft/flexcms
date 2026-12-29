<?php

declare(strict_types=1);

namespace Chatom\Errors\Enums;

use Packman\Attributes\Api;

/** Stable core error codes. Adding a code is MINOR; removing or renaming one is MAJOR. */
#[Api(since: '1.0')]
enum ErrorCode: string
{
    case RequestFailed = 'request_failed';
    case RequestTooLarge = 'request_too_large';
    case ServiceUnavailable = 'service_unavailable';
    case NotFound = 'not_found';
    case MethodNotAllowed = 'method_not_allowed';
    case ActorNotFound = 'actor_not_found';
    case InvalidCommand = 'invalid_command';
    case UnknownActorType = 'unknown_actor_type';
    case UnknownEvent = 'unknown_event';
    case ActionNotAllowed = 'action_not_allowed';
    case CapabilityAbsent = 'capability_absent';
    case ChannelArchived = 'channel_archived';
    case ChannelNotFound = 'channel_not_found';
    case DirectChannelsUnsupported = 'direct_channels_unsupported';
    case DuplicateExtension = 'duplicate_extension';
    case ExtensionInstanceNotFound = 'extension_instance_not_found';
    case ExtensionNotInteractive = 'extension_not_interactive';
    case FingerprintMismatch = 'fingerprint_mismatch';
    case FingerprintVersion = 'fingerprint_version';
    case Frozen = 'frozen';
    case FrozenDefinition = 'frozen_definition';
    case FeatureUnavailable = 'feature_unavailable';
    case InternalError = 'internal_error';
    case InvalidChannelType = 'invalid_channel_type';
    case InvalidConfiguration = 'invalid_configuration';
    case InvalidExtensionDefinition = 'invalid_extension_definition';
    case InvalidIntent = 'invalid_intent';
    case InvalidPipeline = 'invalid_pipeline';
    case InvalidPlugin = 'invalid_plugin';
    case InvalidPluginGraph = 'invalid_plugin_graph';
    case InvalidSchema = 'invalid_schema';
    case PipelineViolation = 'pipeline_violation';
    case MessageNotFound = 'message_not_found';
    case MessageRejected = 'message_rejected';
    case MixedConnection = 'mixed_connection';
    case NotAMember = 'not_a_member';
    case RateLimitExceeded = 'rate_limit_exceeded';
    case RepairRefused = 'repair_refused';
    case RepairScanUnsupported = 'repair_scan_unsupported';
    case ReactionNotAllowed = 'reaction_not_allowed';
    case ReceiptContention = 'receipt_contention';
    case ReceiptIsolation = 'receipt_isolation';
    case ReceiptIntent = 'receipt_intent';
    case SchemaConflict = 'schema_conflict';
    case SharedStorage = 'shared_storage';
    case SpaceDefinitionDrift = 'space_definition_drift';
    case StaleRevision = 'stale_revision';
    case StaleScope = 'stale_scope';
    case StorageDriverUnavailable = 'storage_driver_unavailable';
    case Unauthorized = 'unauthorized';
    case Unauthenticated = 'unauthenticated';
    case UnknownExtension = 'unknown_extension';
    case UnknownSpace = 'unknown_space';
    case UnknownSpaceConnection = 'unknown_space_connection';
    case ValidationFailed = 'validation_failed';

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::MethodNotAllowed => ErrorCategory::MethodNotAllowed,
            self::NotFound,
            self::ChannelNotFound,
            self::MessageNotFound,
            self::ExtensionInstanceNotFound,
            self::UnknownSpace,
            self::ActorNotFound => ErrorCategory::NotFound,
            self::NotAMember,
            self::ActionNotAllowed,
            self::ReactionNotAllowed,
            self::Unauthorized => ErrorCategory::Forbidden,
            self::Unauthenticated => ErrorCategory::Unauthenticated,
            self::StaleRevision => ErrorCategory::PreconditionFailed,
            self::FingerprintMismatch,
            self::FingerprintVersion,
            self::DuplicateExtension,
            self::ReceiptContention,
            self::ReceiptIsolation,
            self::ReceiptIntent,
            self::SchemaConflict,
            self::SpaceDefinitionDrift,
            self::ChannelArchived,
            self::Frozen => ErrorCategory::Conflict,
            self::RateLimitExceeded => ErrorCategory::RateLimited,
            self::RequestTooLarge => ErrorCategory::TooLarge,
            self::ServiceUnavailable,
            self::StorageDriverUnavailable => ErrorCategory::Unavailable,
            self::FeatureUnavailable => ErrorCategory::NotImplemented,
            self::InvalidExtensionDefinition,
            self::InvalidPipeline,
            self::InvalidPlugin,
            self::InvalidPluginGraph,
            self::PipelineViolation,
            self::InternalError => ErrorCategory::Internal,
            self::RequestFailed,
            self::InvalidCommand,
            self::UnknownActorType,
            self::UnknownEvent,
            self::CapabilityAbsent,
            self::DirectChannelsUnsupported,
            self::ExtensionNotInteractive,
            self::FrozenDefinition,
            self::InvalidChannelType,
            self::InvalidConfiguration,
            self::InvalidIntent,
            self::InvalidSchema,
            self::MessageRejected,
            self::MixedConnection,
            self::RepairRefused,
            self::RepairScanUnsupported,
            self::SharedStorage,
            self::StaleScope,
            self::UnknownExtension,
            self::UnknownSpaceConnection,
            self::ValidationFailed => ErrorCategory::Invalid,
        };
    }
}
