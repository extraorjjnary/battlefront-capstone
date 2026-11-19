<?php

namespace App\Http\Requests\Administration;

use App\Actions\Forecasting\MonthlyForecastInput;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class GenerateForecastRequest extends FormRequest
{
    private ?CarbonImmutable $referenceMonth = null;

    public function referenceMonth(): CarbonImmutable
    {
        return $this->referenceMonth ??= CarbonImmutable::now(config('app.timezone'))->startOfMonth();
    }

    public function authorize(): bool
    {
        return $this->user()?->can('access-administration') ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $rules = [
            'product_id' => ['required', 'integer', 'exists:products,id'],
        ];
        if ($this->hasAny(['start_month', 'end_month'])) {
            $rules['start_month'] = ['required', 'string', 'date_format:Y-m'];
            $rules['end_month'] = ['required', 'string', 'date_format:Y-m'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'product_id.required' => 'Select a product.',
            'product_id.integer' => 'Select a valid product.',
            'product_id.exists' => 'The selected product no longer exists.',
        ];
    }

    /** @return list<Closure> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach (array_diff(array_keys($this->all()), ['product_id', 'start_month', 'end_month', '_token']) as $field) {
                    $validator->errors()->add((string) $field, 'This forecast option is set automatically.');
                }

                $start = $this->input('start_month');
                $end = $this->input('end_month');
                if ($validator->errors()->hasAny(['start_month', 'end_month']) || ! is_string($start) || ! is_string($end)) {
                    return;
                }

                $current = $this->referenceMonth();
                $first = $current->format('Y-m');
                $last = $current->addMonths(MonthlyForecastInput::MAX_MONTHS - 1)->format('Y-m');
                foreach (['start_month' => $start, 'end_month' => $end] as $field => $month) {
                    if ($month < $first || $month > $last) {
                        $validator->errors()->add($field, 'Choose a month within the current 12-month window.');
                    }
                }
                if ($end < $start) {
                    $validator->errors()->add('end_month', 'The end month must be the same as or after the start month.');
                }
            },
        ];
    }

    /** @return array{start: string, end_exclusive: string}|null */
    public function targetPeriod(): ?array
    {
        $dates = $this->safe()->only(['start_month', 'end_month']);
        if ($dates === []) {
            return null;
        }

        return [
            'start' => $dates['start_month'].'-01',
            'end_exclusive' => CarbonImmutable::parse($dates['end_month'].'-01', $this->referenceMonth()->timezone)->addMonth()->toDateString(),
        ];
    }
}
