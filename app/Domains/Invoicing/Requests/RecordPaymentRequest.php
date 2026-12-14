<?php

namespace App\Domains\Invoicing\Requests;

use App\Domains\Invoicing\DTOs\RecordPaymentData;
use App\Domains\Invoicing\Enums\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $invoice = $this->route('invoice');

        return $this->user()->can('recordPayment', $invoice)
            && ($this->input('payment_method') !== PaymentMethod::Compensation->value
                || $this->user()->can('manageCompensation', $invoice));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isCompensation = $this->input('payment_method') === PaymentMethod::Compensation->value;

        return [
            'amount' => 'required|numeric|min:0.01|max:99999999.99',
            'payment_date' => 'required|date',
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'reference' => 'nullable|string|max:100',
            'bank_account_code' => [Rule::excludeIf($isCompensation), 'nullable', 'string', 'max:20'],
            'compensation_mode' => [
                Rule::excludeIf(! $isCompensation),
                'required',
                Rule::in([RecordPaymentData::COMPENSATION_MATCH, RecordPaymentData::COMPENSATION_CREATE]),
            ],
            'transaction_line_id' => [
                Rule::excludeIf(! $isCompensation || $this->input('compensation_mode') !== RecordPaymentData::COMPENSATION_MATCH),
                'required',
                'integer',
            ],
            'counter_account_id' => [
                Rule::excludeIf(! $isCompensation || $this->input('compensation_mode') !== RecordPaymentData::COMPENSATION_CREATE),
                'required',
                'integer',
            ],
            'description' => [
                Rule::excludeIf(! $isCompensation || $this->input('compensation_mode') !== RecordPaymentData::COMPENSATION_CREATE),
                'nullable',
                'string',
                'max:255',
            ],
        ];
    }
}
