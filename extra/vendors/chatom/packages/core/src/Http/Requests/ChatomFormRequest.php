<?php

declare(strict_types=1);

namespace Chatom\Http\Requests;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Http\Internal\Contract\HttpError;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Package FormRequests share the `{error, message, errors}` validation body so
 * 422 is never a second envelope. A write body may carry only the fields its
 * rules() name (plus the `space` selector every endpoint reads): an unknown or
 * misspelled field is a 422 at its pointer, never silently dropped.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class ChatomFormRequest extends FormRequest
{
    public const string UNKNOWN_FIELD = 'The field is not accepted by this endpoint.';

    /** Body fields every endpoint accepts besides its rules: the space selector. */
    private const array SHARED_FIELDS = ['space'];

    protected function getValidatorInstance(): Validator
    {
        $validator = parent::getValidatorInstance();

        if ($this->isMethodSafe()) {
            return $validator;
        }

        $validator->after(function (Validator $validator): void {
            foreach ($this->unknownFields() as $field) {
                $validator->errors()->add($field, self::UNKNOWN_FIELD);
            }
        });

        return $validator;
    }

    /** @return list<string> */
    private function unknownFields(): array
    {
        $allowed = self::SHARED_FIELDS;
        foreach (array_keys($this->validationRules()) as $rule) {
            $allowed[] = explode('.', (string) $rule, 2)[0];
        }
        $sent = array_merge(array_keys($this->getInputSource()->all()), array_keys($this->allFiles()));

        return array_values(array_diff(array_map(strval(...), array_unique($sent)), $allowed));
    }

    protected function failedValidation(Validator $validator): void
    {
        HttpError::validation(
            errors: array_map(array_values(...), $validator->errors()->toArray()),
            message: (bool) ($message = $validator->errors()->first()) ? $message : 'The given data was invalid.',
        );
    }

    protected function failedAuthorization(): void
    {
        HttpError::abort(ErrorCode::ActionNotAllowed, 'This action is unauthorized.');
    }
}
