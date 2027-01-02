<?php

namespace App\Domains\Api\Requests;

use App\Domains\Api\Support\ExternalReference;
use App\Domains\Contacts\Enums\ContactType;
use App\Domains\Contacts\Models\Contact;
use App\Domains\Contacts\Validation\ContactValidationRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ContactApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...ExternalReference::rules($this),
            'type' => ['nullable', Rule::in(array_column(ContactType::cases(), 'value'))],
            'name' => [$this->isMethod('POST') ? 'required' : 'sometimes', 'string', 'max:255'],
            'customer_number' => ContactValidationRules::customerNumber($this->editedContactUuid()),
            'salutation' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:2'],
            'country_name' => ['nullable', 'string', 'max:100'],
            'vat_number' => ['nullable', 'string', 'max:50'],
            'iban' => ['nullable', 'string', 'max:50'],
            'bic' => ['nullable', 'string', 'max:20'],
            'default_expense_category' => ['nullable', 'string', 'max:255'],
            'currency' => ['nullable', 'string', 'size:3'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'default_cost_center_id' => ContactValidationRules::defaultCostCenter(),
            'notes' => ['nullable', 'array'],
            'internal_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** The contact addressed by the URL or, for an upsert, by its external reference. */
    private function editedContactUuid(): ?string
    {
        $contact = $this->route('contact');
        if ($contact instanceof Contact) {
            return $contact->uuid;
        }

        $source = $this->input('external_source');
        $id = $this->input('external_id');
        if (! $this->routeIs('api.*.upsert') || ! is_string($source) || ! is_string($id)) {
            return null;
        }

        return Contact::withTrashed()
            ->where('external_source', $source)
            ->where('external_id', $id)
            ->first()?->uuid;
    }
}
