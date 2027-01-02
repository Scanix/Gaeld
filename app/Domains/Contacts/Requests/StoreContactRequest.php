<?php

namespace App\Domains\Contacts\Requests;

use App\Domains\Contacts\Validation\ContactValidationRules;
use Illuminate\Foundation\Http\FormRequest;

class StoreContactRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        // Also validates updates, where the route carries the contact's UUID.
        $contact = $this->route('contact');

        return ContactValidationRules::store(is_string($contact) ? $contact : null);
    }
}
