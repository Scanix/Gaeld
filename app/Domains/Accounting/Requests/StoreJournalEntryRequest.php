<?php

namespace App\Domains\Accounting\Requests;

use App\Domains\Accounting\Models\JournalEntry;
use App\Domains\Accounting\Support\CostCenterAssignment;
use App\Domains\Organizations\Services\CurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreJournalEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $journalEntry = $this->route('journalEntry');

        return $this->user()?->can(
            $journalEntry instanceof JournalEntry ? 'update' : 'create',
            $journalEntry instanceof JournalEntry ? $journalEntry : JournalEntry::class,
        ) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $orgId = app(CurrentOrganization::class)->id();
        $draft = $this->route('journalEntry');
        $centres = CostCenterAssignment::rules($orgId);
        $existing = $draft instanceof JournalEntry ? $draft->loadMissing('lines')->lines->keyBy('id') : collect();

        return [
            'date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_posted' => ['sometimes', 'boolean'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.id' => ['nullable', 'integer', 'distinct', Rule::in($existing->keys())],
            'lines.*.account_id' => [
                'required',
                'integer',
                Rule::exists('accounts', 'id')
                    ->where('organization_id', $orgId)
                    ->where('is_active', true),
            ],
            'lines.*.debit' => ['required', 'numeric', 'min:0', 'max:99999999999.99'],
            'lines.*.credit' => ['required', 'numeric', 'min:0', 'max:99999999999.99'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
            'lines.*.cost_center_id' => Rule::forEach(static function (mixed $value, string $attribute, array $data, mixed $line) use ($existing, $centres): array {
                $id = $line['id'] ?? null;
                $original = is_int($id) || is_string($id) ? $existing->get($id) : null;
                if ($original?->cost_center_id !== null && (is_int($value) || is_string($value))
                    && (string) $value === $original->cost_center_id
                    && is_scalar($line['account_id'] ?? null) && (string) $line['account_id'] === (string) $original->account_id) {
                    return ['integer'];
                }

                return $centres;
            }),
        ];
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        $data = parent::validationData();
        $draft = $this->route('journalEntry');
        if (! $draft instanceof JournalEntry || ! is_array($data['lines'] ?? null)) {
            return $data;
        }

        // A hidden selector must not turn a description edit into a deallocation.
        $existing = $draft->lines->keyBy('id');
        foreach ($data['lines'] as $index => $line) {
            $id = $line['id'] ?? null;
            $previous = is_int($id) || is_string($id) ? $existing->get($id) : null;
            if ($previous?->cost_center_id !== null && ! array_key_exists('cost_center_id', $line)) {
                $data['lines'][$index]['cost_center_id'] = $previous->cost_center_id;
            }
        }

        return $data;
    }
}
