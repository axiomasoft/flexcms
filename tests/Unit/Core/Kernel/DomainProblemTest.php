<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\FieldViolation;
use FlexCMS\Kernel\Problem\ProblemCategory;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DomainProblemTest extends TestCase
{
    public function test_problem_category_maps_all_eleven_statuses_and_retryability_defaults(): void
    {
        $expected = [
            [ProblemCategory::Validation, 422, false],
            [ProblemCategory::Authentication, 401, false],
            [ProblemCategory::Authorization, 403, false],
            [ProblemCategory::NotFound, 404, false],
            [ProblemCategory::Conflict, 409, false],
            [ProblemCategory::PreconditionFailed, 412, false],
            [ProblemCategory::EntitlementRequired, 402, false],
            [ProblemCategory::RateLimited, 429, true],
            [ProblemCategory::Timeout, 504, true],
            [ProblemCategory::Unavailable, 503, true],
            [ProblemCategory::Internal, 500, false],
        ];

        self::assertCount(11, ProblemCategory::cases());

        foreach ($expected as [$category, $status, $retryable]) {
            self::assertSame($status, $category->defaultHttpStatus(), $category->name);
            self::assertSame($retryable, $category->isDefaultRetryable(), $category->name);
        }
    }

    public function test_domain_problem_preserves_metadata_violations_legacy_code_and_configurable_urn_prefix(): void
    {
        $previous = new RuntimeException('upstream lock');
        $violation = new FieldViolation('/stage_id', 'stage_gate_missing', 'Mandatory field is empty.');

        $problem = new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'sales.deal_stage_gate_failed',
            detail: 'Deal cannot enter target stage.',
            context: ['deal_id' => '0194f3a0-0010-7000-8000-000000000010', 'missing_fields' => ['amount', 'close_date']],
            violations: [$violation],
            retryable: true,
            httpStatusOverride: 409,
            legacyCode: 'CRM_STAGE_GATE_FAILED',
            retryAfterSeconds: 15,
            previous: $previous,
        );

        self::assertSame(ProblemCategory::Validation, $problem->category);
        self::assertSame('sales.deal_stage_gate_failed', $problem->errorCode);
        self::assertSame('Deal cannot enter target stage.', $problem->getMessage());
        self::assertSame(409, $problem->httpStatus());
        self::assertSame(409, $problem->getCode());
        self::assertTrue($problem->isRetryable());
        self::assertSame('CRM_STAGE_GATE_FAILED', $problem->legacyV1Code());
        self::assertSame(15, $problem->retryAfterSeconds);
        self::assertSame($previous, $problem->getPrevious());
        self::assertSame([$violation], $problem->violations);
        self::assertSame('/stage_id', $problem->violations[0]->pointer);
        self::assertSame('stage_gate_missing', $problem->violations[0]->code);
        self::assertSame('Mandatory field is empty.', $problem->violations[0]->detail);
        self::assertSame('urn:app:error:sales:deal_stage_gate_failed', $problem->problemType());
        self::assertSame('urn:flexcrm:error:sales:deal_stage_gate_failed', $problem->problemType('urn:flexcrm:error:'));

        $defaults = new DomainProblem(
            category: ProblemCategory::RateLimited,
            errorCode: 'ai_metering.rate_limit_exceeded',
            detail: 'Too many requests.',
        );
        self::assertSame(429, $defaults->httpStatus());
        self::assertTrue($defaults->isRetryable());
        self::assertNull($defaults->legacyV1Code());
        self::assertNull($defaults->retryAfterSeconds);
        self::assertSame([], $defaults->context);
        self::assertSame([], $defaults->violations);
    }

    public function test_domain_problem_rejects_invalid_error_codes(): void
    {
        $invalidCodes = [
            'Sales.Deal',
            'no_dot',
            'UPPER.case',
            'sales.Deal',
            'a.reason',
            'sales.x',
            '1sales.deal_failed',
            'sales.deal.extra_dot',
            '',
        ];

        foreach ($invalidCodes as $invalidCode) {
            try {
                new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: $invalidCode,
                    detail: 'Invalid error code fixture.',
                );
                self::fail(sprintf('Expected InvalidArgumentException for errorCode "%s".', $invalidCode));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
