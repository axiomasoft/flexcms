<?php

declare(strict_types=1);

namespace Flex\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Exposes an operation on the signed inter-app Wire RPC surface
 * (`POST /internal/v1/<domain>/[<group>/]<resource>/<kebab-action>`) with deadline budgets.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeWire
{
    public const int MIN_CALLER_BUDGET_MS = Operation::MIN_TIMEOUT_MS;

    public const int MIN_RECEIVER_BUDGET_MS = 151;

    private const string APP_SLUG_PATTERN = '/^[a-z][a-z0-9_-]{1,31}$/D';

    private const string PATH_PATTERN = '#^/internal/v1/[a-z0-9-]+(?:/[a-z0-9-]+){1,2}/[a-z0-9{}_-]+$#D';

    /**
     * @param  list<string>  $allowedCallers
     *
     * @throws InvalidArgumentException when the exposure violates the Wire contract
     */
    public function __construct(
        public string $path,
        public array $allowedCallers,
        public bool $mutation = true,
        public HttpMethod $method = HttpMethod::POST,
        public int $minCallerBudgetMs = self::MIN_CALLER_BUDGET_MS,
        public int $minReceiverBudgetMs = self::MIN_RECEIVER_BUDGET_MS,
    ) {
        if (str_contains($path, '/operations/invoke')) {
            throw new InvalidArgumentException('ExposeWire must not use a blind /operations/invoke endpoint.');
        }

        if (preg_match(self::PATH_PATTERN, $path) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'ExposeWire path "%s" must match /internal/v1/<domain>/[<group>/]<resource>/<kebab-action>.',
                $path,
            ));
        }

        if ($mutation && $method->isSafe()) {
            throw new InvalidArgumentException('Wire mutations require an unsafe HTTP method.');
        }

        self::assertCallerApps($allowedCallers);

        if ($minCallerBudgetMs < self::MIN_CALLER_BUDGET_MS) {
            throw new InvalidArgumentException(sprintf(
                'ExposeWire minCallerBudgetMs must be >= %d.',
                self::MIN_CALLER_BUDGET_MS,
            ));
        }

        if ($minReceiverBudgetMs < self::MIN_RECEIVER_BUDGET_MS) {
            throw new InvalidArgumentException(sprintf(
                'ExposeWire minReceiverBudgetMs must be >= %d.',
                self::MIN_RECEIVER_BUDGET_MS,
            ));
        }

        if ($minCallerBudgetMs <= $minReceiverBudgetMs) {
            throw new InvalidArgumentException('ExposeWire minCallerBudgetMs must be strictly greater than minReceiverBudgetMs.');
        }
    }

    #[\NoDiscard]
    public static function isValidCaller(string $app): bool
    {
        return $app !== 'comms' && preg_match(self::APP_SLUG_PATTERN, $app) === 1;
    }

    #[\NoDiscard]
    public function allowsCaller(string $app): bool
    {
        return in_array($app, $this->allowedCallers, true);
    }

    /**
     * @param  array<mixed>  $apps
     */
    private static function assertCallerApps(array $apps): void
    {
        if ($apps === [] || ! array_is_list($apps)) {
            throw new InvalidArgumentException('ExposeWire allowedCallers must be a non-empty list.');
        }

        $seen = [];
        foreach ($apps as $app) {
            if (! is_string($app)) {
                throw new InvalidArgumentException('ExposeWire allowedCallers must contain only strings.');
            }

            if (! self::isValidCaller($app)) {
                throw new InvalidArgumentException(sprintf('ExposeWire caller app "%s" is not a canonical app slug.', $app));
            }

            if (isset($seen[$app])) {
                throw new InvalidArgumentException(sprintf('ExposeWire caller app "%s" is listed twice.', $app));
            }

            $seen[$app] = true;
        }
    }
}
