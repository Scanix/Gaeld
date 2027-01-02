<?php

namespace App\Domains\Api\Resources;

use App\Domains\Accounting\Support\CostCenterAssignment;
use App\Domains\Contacts\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Contact */
class ContactResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'external_source' => $this->external_source,
            'external_id' => $this->external_id,
            'id' => $this->uuid,
            'type' => $this->type?->value,
            'name' => $this->name,
            'customer_number' => $this->customer_number,
            'salutation' => $this->salutation,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => $this->address,
            'city' => $this->city,
            'postal_code' => $this->postal_code,
            'country' => $this->country,
            'country_name' => $this->country_name,
            'vat_number' => $this->vat_number,
            'currency' => $this->currency,
            'payment_terms' => $this->payment_terms,
            'default_cost_center_id' => $this->when(
                $this->default_cost_center_id !== null
                    && $request->routeIs('api.contacts.*', 'api.customers.*')
                    && CostCenterAssignment::visible(),
                (string) $this->default_cost_center_id,
            ),
            'contact_persons' => ContactPersonResource::collection($this->whenLoaded('contactPersons')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
