<?php

namespace App\Domains\Accounting\Requests;

use App\Domains\Accounting\Models\Account;
use Illuminate\Foundation\Http\FormRequest;

class AnalyticalReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Account::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->mergeIfMissing([
            'from' => now()->startOfYear()->toDateString(),
            'to' => now()->toDateString(),
        ]);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'cost_center_id' => ['bail', 'nullable', 'integer', 'min:1', 'regex:/^[1-9][0-9]*$/D'],
        ];
    }
}
