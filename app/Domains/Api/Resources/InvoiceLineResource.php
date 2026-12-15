<?php

namespace App\Domains\Api\Resources;

use App\Domains\Accounting\Support\CostCenterAssignment;
use App\Domains\Invoicing\Models\InvoiceLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin InvoiceLine */
class InvoiceLineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'description' => $this->description,
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'discount_percent' => $this->discount_percent,
            'unit' => $this->unit?->value,
            'amount' => $this->amount,
            'vat_rate_id' => $this->vatRate?->uuid,
            'cost_center_id' => $this->when(
                $this->cost_center_id !== null && CostCenterAssignment::visible(),
                (string) $this->cost_center_id,
            ),
            'vat_amount' => $this->vat_amount,
            'sort_order' => $this->sort_order,
        ];
    }
}
