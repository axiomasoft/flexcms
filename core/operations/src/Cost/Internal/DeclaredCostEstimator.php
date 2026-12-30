<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Cost\Internal;

use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use FlexCMS\Operations\Cost\Contracts\OperationCostEstimator;
use FlexCMS\Operations\Cost\Data\ActualCost;
use FlexCMS\Operations\Cost\Data\CostInput;
use FlexCMS\Operations\Cost\Data\EstimatedCost;
use FlexCMS\Operations\Definition\Data\Operation;
use FlexCMS\Operations\Definition\Enums\OperationMode;
use FlexCMS\Operations\Errors\Enums\OperationsErrorCode;
use FlexCMS\Operations\Errors\Exceptions\ApiError;
use FlexCMS\Operations\Validation\Laravel\JsonCanonical;
use Packman\Attributes\Internal;

/** Pure declared-recipe estimator. No database, cache, network or handler reflection. */
#[Internal]
final readonly class DeclaredCostEstimator implements OperationCostEstimator
{
    /** @var array<string, int> */
    private const array DEFAULTS = [
        'base' => 1,
        'row' => 0,
        'field' => 0,
        'relation' => 0,
        'attribute_filter' => 0,
        'highlight' => 0,
        'side_effect' => 0,
        'max_units' => 10000,
    ];

    public function estimate(Operation $operation, CostInput $input): EstimatedCost
    {
        $recipe = $this->recipe($operation);
        $units = $this->units(operation: $operation, input: $input, recipe: $recipe);

        return new EstimatedCost(
            units: $units,
            recipeHash: hash('sha256', JsonCanonical::encode($recipe)),
        );
    }

    public function actual(Operation $operation, CostInput $observed): ActualCost
    {
        return new ActualCost(units: $this->units(operation: $operation, input: $observed, recipe: $this->recipe($operation)));
    }

    /** @return array<string, int> */
    private function recipe(Operation $operation): array
    {
        $recipe = self::DEFAULTS;

        foreach ($operation->cost ?? [] as $key => $value) {
            if (array_key_exists($key, $recipe)) {
                $recipe[$key] = $value;
            }
        }

        return $recipe;
    }

    /** @param  array<string, int>  $recipe */
    private function units(Operation $operation, CostInput $input, array $recipe): int
    {
        $pageRows = $input->pageRows > 0 ? $input->pageRows : $this->declaredPageMaximum($operation);
        $exportRows = $input->exportRows;

        if ($exportRows === 0 && $recipe['row'] > 0 && in_array($operation->mode, [OperationMode::BulkQuery, OperationMode::BulkCommand], true) && $pageRows === 0) {
            throw new ApiError(errorCode: OperationsErrorCode::ValidationFailed, status: 422, message: 'Export requires a bounded row count.');
        }

        $units = $recipe['base'];
        $units = $this->add(left: $units, right: $this->multiply(left: $recipe['row'], right: max($pageRows, $exportRows)));
        $units = $this->add(left: $units, right: $this->multiply(left: $recipe['field'], right: $input->selectedFields));
        $units = $this->add(left: $units, right: $this->multiply(left: $recipe['relation'], right: $input->relationNodes));
        $units = $this->add(left: $units, right: $this->multiply(left: $recipe['attribute_filter'], right: $input->attributeFilters));
        $units = $this->add(left: $units, right: $this->multiply(left: $recipe['highlight'], right: $input->highlight ? 1 : 0));
        $units = $this->add(left: $units, right: $this->multiply(left: $recipe['side_effect'], right: $input->sideEffects));

        if ($units > $recipe['max_units']) {
            throw new ApiError(errorCode: OperationsErrorCode::ValidationFailed, status: 422, message: 'Operation cost exceeds the declared maximum.');
        }

        return $units;
    }

    private function declaredPageMaximum(Operation $operation): int
    {
        foreach (['max', 'max_rows', 'limit'] as $key) {
            $value = JsonDocuments::optionalMap($operation->pagination)[$key] ?? null;

            if (is_int($value) && $value >= 0) {
                return $value;
            }
        }

        return 0;
    }

    private function add(int $left, int $right): int
    {
        if ($right > 0 && $left > PHP_INT_MAX - $right) {
            throw new ApiError(errorCode: OperationsErrorCode::ValidationFailed, status: 422, message: 'Operation cost overflow.');
        }

        return $left + $right;
    }

    private function multiply(int $left, int $right): int
    {
        if ($left === 0 || $right === 0) {
            return 0;
        }

        if ($right > 0 && $left > intdiv(PHP_INT_MAX, $right)) {
            throw new ApiError(errorCode: OperationsErrorCode::ValidationFailed, status: 422, message: 'Operation cost overflow.');
        }

        return $left * $right;
    }
}
