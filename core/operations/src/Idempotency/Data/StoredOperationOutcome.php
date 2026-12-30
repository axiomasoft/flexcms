<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Idempotency\Data;

use FlexCMS\Foundation\Data\Data\JsonDocument;
use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use FlexCMS\Foundation\Errors\Enums\CoreErrorCode;
use FlexCMS\Operations\Cost\Data\BudgetReceipt;
use FlexCMS\Operations\Errors\Exceptions\ApiError;
use FlexCMS\Operations\Invocation\Data\AcceptedOperation;
use FlexCMS\Operations\Invocation\Data\OperationResult;
use FlexCMS\Operations\Validation\Laravel\JsonCanonical;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Errors\Contracts\ProblemRegistry;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\ProblemRegistryException;
use ValueError;

/** Canonical transport-neutral operation result persisted for semantic replay. */
#[Api(since: '1.0')]
final readonly class StoredOperationOutcome
{
    private function __construct(
        public string $kind,
        /** JSON value captured at the integration boundary. */
        public ?JsonDocument $data,
        public ?string $errorCode,
        public ?int $errorStatus,
        public ?string $errorMessage,
        /** JSON value captured at the integration boundary. */
        public JsonDocument $errorDetails,
        public ?string $errorCategory,
        public bool $errorRetryable,
        public ?string $errorPath,
        public ?BudgetReceipt $budgetReceipt = null,
        public ?AcceptedOperation $accepted = null,
    ) {}

    /** Immutable JSON value. */
    public static function success(JsonDocument $data, ?BudgetReceipt $budgetReceipt = null, ?AcceptedOperation $accepted = null): self
    {
        return new self(kind: 'success', data: JsonDocuments::nullable($data), errorCode: null, errorStatus: null, errorMessage: null, errorDetails: JsonDocuments::capture([]), errorCategory: null, errorRetryable: false, errorPath: null, budgetReceipt: $budgetReceipt, accepted: $accepted);
    }

    public static function failure(ApiError $error): self
    {
        $descriptor = $error->errorDescriptor();

        return new self(
            kind: 'error',
            data: JsonDocuments::nullable(null),
            errorCode: $error->errorCode,
            errorStatus: $error->status,
            errorMessage: $error->getMessage(),
            errorDetails: JsonDocuments::capture(JsonDocuments::map($error->details)),
            errorCategory: $descriptor->category->value,
            errorRetryable: $error->retryable,
            errorPath: $error->path,
        );
    }

    public static function fromCanonicalJson(string $json, ProblemRegistry $problems): self
    {
        $payload = JsonCanonical::decodeObject($json);

        if ($payload === null || JsonCanonical::encode($payload) !== $json) {
            throw new InvalidArgumentException('Stored operation outcome must be a canonical JSON object.');
        }

        $kind = $payload['kind'] ?? null;
        $rootKeys = array_keys($payload);
        sort($rootKeys);

        if ($kind === 'success' && is_array($payload['data'] ?? null)
            && array_diff($rootKeys, ['accepted', 'budget', 'data', 'kind']) === []) {
            $receipt = null;
            $budget = $payload['budget'] ?? null;

            if (array_key_exists('budget', $payload)) {
                if (! is_array($budget) || array_keys($budget) !== ['actual_units', 'reservation_id']
                    || ! is_int($budget['actual_units']) || ! is_string($budget['reservation_id'])) {
                    throw new InvalidArgumentException('Stored operation budget has an invalid shape.');
                }
                $receipt = new BudgetReceipt(reservationId: $budget['reservation_id'], actualUnits: $budget['actual_units']);
            }

            $accepted = null;
            $reference = $payload['accepted'] ?? null;

            if (array_key_exists('accepted', $payload)) {
                if (! is_array($reference) || array_keys($reference) !== ['operation_ref', 'status_uri']
                    || ! is_string($reference['operation_ref']) || ! is_string($reference['status_uri'])) {
                    throw new InvalidArgumentException('Stored operation acceptance has an invalid shape.');
                }
                $accepted = new AcceptedOperation(operationRef: $reference['operation_ref'], statusUri: $reference['status_uri']);
            }

            return self::success(data: JsonDocuments::capture($payload['data']), budgetReceipt: $receipt, accepted: $accepted);
        }

        $error = $payload['error'] ?? null;

        if ($kind !== 'error' || $rootKeys !== ['error', 'kind'] || ! is_array($error) || array_is_list($error)) {
            throw new InvalidArgumentException('Stored operation outcome has an invalid shape.');
        }

        $errorKeys = array_keys($error);
        sort($errorKeys);

        if ($errorKeys !== ['category', 'code', 'details', 'message', 'path', 'retryable', 'status']) {
            throw new InvalidArgumentException('Stored operation error has an invalid shape.');
        }

        $code = $error['code'] ?? null;
        $status = $error['status'] ?? null;
        $message = $error['message'] ?? null;
        $details = $error['details'] ?? null;
        $category = $error['category'] ?? null;
        $retryable = $error['retryable'] ?? null;
        $path = $error['path'] ?? null;

        if (! is_string($code) || ! is_int($status) || ! is_string($message)
            || ! is_array($details) || ! is_string($category) || ! is_bool($retryable)
            || ($path !== null && ! is_string($path))) {
            throw new InvalidArgumentException('Stored operation error has an invalid shape.');
        }

        try {
            $identity = $problems->fromWire($code)->code;
            $occurrence = new ApiError(errorCode: $identity, status: $status, message: $message, details: JsonDocuments::capture($details), category: ErrorCategory::from($category), retryable: $retryable, path: $path);
            $problems->assertOccurrence(descriptor: $occurrence->errorDescriptor(), status: $status);
        } catch (ProblemRegistryException|InvalidArgumentException|ValueError) {
            return self::failure(new ApiError(errorCode: CoreErrorCode::InternalError, status: 500, message: 'Operation could not be completed.', category: ErrorCategory::Internal));
        }

        return new self(
            kind: 'error',
            data: JsonDocuments::nullable(null),
            errorCode: $code,
            errorStatus: $status,
            errorMessage: $message,
            errorDetails: JsonDocuments::capture($details),
            errorCategory: ErrorCategory::from($category)->value,
            errorRetryable: $retryable,
            errorPath: $path,
        );
    }

    public function canonicalJson(): string
    {
        return JsonCanonical::encode($this->kind === 'success'
            ? [
                'data' => JsonDocuments::optionalArray($this->data), 'kind' => 'success',
                ...($this->accepted === null ? [] : ['accepted' => [
                    'operation_ref' => $this->accepted->operationRef,
                    'status_uri' => $this->accepted->statusUri,
                ]]),
                ...($this->budgetReceipt === null ? [] : ['budget' => [
                    'actual_units' => $this->budgetReceipt->actualUnits,
                    'reservation_id' => $this->budgetReceipt->reservationId,
                ]]),
            ]
            : [
                'error' => [
                    'category' => $this->errorCategory,
                    'code' => $this->errorCode,
                    'details' => JsonDocuments::map($this->errorDetails),
                    'message' => $this->errorMessage,
                    'path' => $this->errorPath,
                    'retryable' => $this->errorRetryable,
                    'status' => $this->errorStatus,
                ],
                'kind' => 'error',
            ]);
    }

    public function result(bool $replayed): OperationResult
    {
        if ($this->kind !== 'success' || $this->data === null) {
            throw new InvalidArgumentException('An error outcome cannot become an operation result.');
        }

        return new OperationResult(data: JsonDocuments::capture($this->data), replayed: $replayed, accepted: $this->accepted);
    }

    public function error(ProblemRegistry $problems): ApiError
    {
        if ($this->kind !== 'error' || $this->errorCode === null || $this->errorStatus === null
            || $this->errorMessage === null || $this->errorCategory === null) {
            throw new InvalidArgumentException('A success outcome cannot become an API error.');
        }

        return new ApiError(
            errorCode: $problems->fromWire($this->errorCode)->code,
            status: $this->errorStatus,
            message: $this->errorMessage,
            details: JsonDocuments::capture($this->errorDetails),
            category: ErrorCategory::from($this->errorCategory),
            retryable: $this->errorRetryable,
            path: $this->errorPath,
        );
    }
}
