<?php

declare(strict_types=1);
use CoreX\Schema\Analysis\MigrationInspector;
use CoreX\Schema\Analysis\MigrationStaticAnalyzer;
use CoreX\Schema\Analysis\PlanIndexValidator;
use CoreX\Schema\Analysis\SqlTokenLexer;
use CoreX\Schema\Contracts\VendorMigrationResolver;
use CoreX\Schema\Data\SchemaCatalogSnapshot;
use CoreX\Schema\Data\SchemaComposition;
use CoreX\Schema\Data\SchemaDiff;
use CoreX\Schema\Data\SchemaExecutionHooks;
use CoreX\Schema\Data\SchemaPlan;
use CoreX\Schema\Data\SchemaPolicy;
use CoreX\Schema\Data\SchemaReport;
use CoreX\Schema\Exceptions\SchemaDriftException;
use CoreX\Schema\Exceptions\SchemaException;
use CoreX\Schema\Exceptions\SchemaLockTimeoutException;
use CoreX\Schema\Exceptions\SchemaPlanException;
use CoreX\Schema\Exceptions\SchemaSplitConnectionException;
use CoreX\Schema\Exceptions\UnsafeDatabaseResetException;
use CoreX\Schema\Execution\ApplySchema;
use CoreX\Schema\Execution\CompareSchema;
use CoreX\Schema\Execution\DisposableDatabaseGuard;
use CoreX\Schema\Execution\PlanSchema;
use CoreX\Schema\Execution\SchemaGroupExecutor;
use CoreX\Schema\Execution\SchemaLockGuard;
use CoreX\Schema\Introspection\CatalogDeltaValidator;
use CoreX\Schema\Introspection\CatalogSnapshotDiffer;
use CoreX\Schema\Introspection\PgCatalogIntrospector;
use FlexCMS\Trust\Verify\BlockDataVerifier;
use FlexCMS\Trust\Verify\CanonicalJson;
use FlexCMS\Trust\Verify\Data\DeliveryRequest;
use FlexCMS\Trust\Verify\Data\ExternalCheckpoint;
use FlexCMS\Trust\Verify\Data\InstallationIdentity;
use FlexCMS\Trust\Verify\Data\ReceiptDecision;
use FlexCMS\Trust\Verify\Data\ReleaseExpectation;
use FlexCMS\Trust\Verify\Data\RequestedAction;
use FlexCMS\Trust\Verify\Data\SequenceDecision;
use FlexCMS\Trust\Verify\Data\SequenceFloor;
use FlexCMS\Trust\Verify\Data\TrustKey;
use FlexCMS\Trust\Verify\Data\TrustRoots;
use FlexCMS\Trust\Verify\Data\VerificationPurpose;
use FlexCMS\Trust\Verify\Data\VerifiedDelivery;
use FlexCMS\Trust\Verify\Data\VerifiedManifest;
use FlexCMS\Trust\Verify\Data\VerifiedPayload;
use FlexCMS\Trust\Verify\Data\VerifiedReceipt;
use FlexCMS\Trust\Verify\Data\VerifiedTrustRoots;
use FlexCMS\Trust\Verify\EnvelopeVerifier;
use FlexCMS\Trust\Verify\ReceiptVerifier;
use FlexCMS\Trust\Verify\ReleaseVerifier;
use FlexCMS\Trust\Verify\RotateTrust;
use FlexCMS\Trust\Verify\SequenceGuard;
use FlexCMS\Trust\Verify\TrustException;

/**
 * Dev-only legacy class aliases so untouched out-of-writeSet tests (e.g., DeliverySchemaProxyTest
 * and legacy test fixtures) continue to resolve removed FlexCMS\Delivery\* FQCNs during P04.
 * Production code uses CoreX\Schema\*, FlexCMS\Trust\*, FlexCMS\Bootstrapper\*, FlexCMS\Setup\*,
 * and FlexCMS\System\* directly (enforced by fail-fast grep).
 */
$aliases = [
    // 27 CoreX\Schema\* aliases
    VendorMigrationResolver::class => FlexCMS\Delivery\Schema\Contracts\VendorMigrationResolver::class,
    PgCatalogIntrospector::class => FlexCMS\Delivery\Schema\PgCatalogIntrospector::class,
    CatalogSnapshotDiffer::class => FlexCMS\Delivery\Schema\CatalogSnapshotDiffer::class,
    CatalogDeltaValidator::class => FlexCMS\Delivery\Schema\CatalogDeltaValidator::class,
    SqlTokenLexer::class => FlexCMS\Delivery\Schema\SqlTokenLexer::class,
    MigrationStaticAnalyzer::class => FlexCMS\Delivery\Schema\MigrationStaticAnalyzer::class,
    MigrationInspector::class => FlexCMS\Delivery\Schema\MigrationInspector::class,
    PlanIndexValidator::class => FlexCMS\Delivery\Schema\PlanIndexValidator::class,
    ApplySchema::class => FlexCMS\Delivery\Schema\ApplySchema::class,
    CompareSchema::class => FlexCMS\Delivery\Schema\CompareSchema::class,
    PlanSchema::class => FlexCMS\Delivery\Schema\PlanSchema::class,
    SchemaGroupExecutor::class => FlexCMS\Delivery\Schema\SchemaGroupExecutor::class,
    SchemaLockGuard::class => FlexCMS\Delivery\Schema\SchemaLockGuard::class,
    DisposableDatabaseGuard::class => FlexCMS\Delivery\Schema\DisposableDatabaseGuard::class,
    SchemaCatalogSnapshot::class => FlexCMS\Delivery\Schema\SchemaCatalogSnapshot::class,
    SchemaComposition::class => FlexCMS\Delivery\Schema\SchemaComposition::class,
    SchemaDiff::class => FlexCMS\Delivery\Schema\SchemaDiff::class,
    SchemaExecutionHooks::class => FlexCMS\Delivery\Schema\SchemaExecutionHooks::class,
    SchemaPlan::class => FlexCMS\Delivery\Schema\SchemaPlan::class,
    SchemaPolicy::class => FlexCMS\Delivery\Schema\SchemaPolicy::class,
    SchemaReport::class => FlexCMS\Delivery\Schema\SchemaReport::class,
    SchemaException::class => FlexCMS\Delivery\Schema\Exceptions\SchemaException::class,
    SchemaDriftException::class => FlexCMS\Delivery\Schema\Exceptions\SchemaDriftException::class,
    SchemaLockTimeoutException::class => FlexCMS\Delivery\Schema\Exceptions\SchemaLockTimeoutException::class,
    SchemaPlanException::class => FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException::class,
    SchemaSplitConnectionException::class => FlexCMS\Delivery\Schema\Exceptions\SchemaSplitConnectionException::class,
    UnsafeDatabaseResetException::class => FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException::class,

    // Trust aliases for untouched tests/Support/Publisher/* and tests/Issuer/*
    CanonicalJson::class => FlexCMS\Delivery\Trust\CanonicalJson::class,
    TrustException::class => FlexCMS\Delivery\Trust\TrustException::class,
    EnvelopeVerifier::class => FlexCMS\Delivery\Trust\EnvelopeVerifier::class,
    ReleaseVerifier::class => FlexCMS\Delivery\Trust\ReleaseVerifier::class,
    ReceiptVerifier::class => FlexCMS\Delivery\Trust\ReceiptVerifier::class,
    BlockDataVerifier::class => FlexCMS\Delivery\Trust\BlockDataVerifier::class,
    RotateTrust::class => FlexCMS\Delivery\Trust\RotateTrust::class,
    SequenceGuard::class => FlexCMS\Delivery\Trust\SequenceGuard::class,
    TrustKey::class => FlexCMS\Delivery\Trust\Data\TrustKey::class,
    TrustRoots::class => FlexCMS\Delivery\Trust\Data\TrustRoots::class,
    VerificationPurpose::class => FlexCMS\Delivery\Trust\Data\VerificationPurpose::class,
    ReleaseExpectation::class => FlexCMS\Delivery\Trust\Data\ReleaseExpectation::class,
    VerifiedManifest::class => FlexCMS\Delivery\Trust\Data\VerifiedManifest::class,
    VerifiedPayload::class => FlexCMS\Delivery\Trust\Data\VerifiedPayload::class,
    VerifiedReceipt::class => FlexCMS\Delivery\Trust\Data\VerifiedReceipt::class,
    VerifiedDelivery::class => FlexCMS\Delivery\Trust\Data\VerifiedDelivery::class,
    VerifiedTrustRoots::class => FlexCMS\Delivery\Trust\Data\VerifiedTrustRoots::class,
    DeliveryRequest::class => FlexCMS\Delivery\Trust\Data\DeliveryRequest::class,
    InstallationIdentity::class => FlexCMS\Delivery\Trust\Data\InstallationIdentity::class,
    SequenceFloor::class => FlexCMS\Delivery\Trust\Data\SequenceFloor::class,
    SequenceDecision::class => FlexCMS\Delivery\Trust\Data\SequenceDecision::class,
    ExternalCheckpoint::class => FlexCMS\Delivery\Trust\Data\ExternalCheckpoint::class,
    ReceiptDecision::class => FlexCMS\Delivery\Trust\Data\ReceiptDecision::class,
    RequestedAction::class => FlexCMS\Delivery\Trust\Data\RequestedAction::class,
];

foreach ($aliases as $target => $legacy) {
    if (! class_exists($legacy, false) && ! interface_exists($legacy, false) && ! enum_exists($legacy, false)) {
        if (class_exists($target) || interface_exists($target) || enum_exists($target)) {
            class_alias($target, $legacy);
        }
    }
}
