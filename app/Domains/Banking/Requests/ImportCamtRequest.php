<?php

namespace App\Domains\Banking\Requests;

use App\Domains\Banking\Models\BankAccount;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ImportCamtRequest extends FormRequest
{
    public function authorize(): bool
    {
        $bankAccount = $this->route('bankAccount');

        return $bankAccount instanceof BankAccount
            && $this->user()?->can('update', $bankAccount) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $file = $this->file('camt_file');
        $csv = $file instanceof UploadedFile && strtolower($file->getClientOriginalExtension()) === 'csv';

        return [
            'camt_file' => [
                'required',
                'file',
                'extensions:xml,csv,sta,mt940,mt9,fin,swi',
                'mimes:xml,csv,txt',
                'max:'.config('uploads.max_size.document'),
            ],
            'csv_mapping' => [Rule::requiredIf($csv), 'nullable', 'array:date,amount,currency,description,reference', 'required_array_keys:date,amount'],
            'csv_mapping.date' => 'integer|min:0',
            'csv_mapping.amount' => 'integer|min:0|different:csv_mapping.date',
            'csv_mapping.currency' => 'nullable|integer|min:0',
            'csv_mapping.description' => 'nullable|integer|min:0',
            'csv_mapping.reference' => 'nullable|integer|min:0',
            'csv_delimiter' => ['nullable', 'string', Rule::in([',', ';', "\t", 'tab', '|'])],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        if ($this->expectsJson()) {
            throw new ValidationException($validator);
        }

        throw new HttpResponseException(
            redirect()->back()
                ->withErrors($validator)
                ->withInput(),
        );
    }
}
