<?php

namespace App\Domains\Api\Resources;

use App\Domains\Accounting\Models\TransactionLine;
use App\Domains\Accounting\Support\CostCenterAssignment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TransactionLine */
class TransactionLineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'account' => [
                'id' => $this->account?->uuid,
                'code' => $this->account?->code,
                'name' => $this->account?->display_name,
                'type' => $this->account?->type->value,
            ],
            'account_code' => $this->account?->code,
            'debit' => (string) $this->debit,
            'credit' => (string) $this->credit,
            'description' => $this->description,
            'cost_center_id' => $this->when($this->cost_center_id !== null && CostCenterAssignment::visible(), $this->cost_center_id),
        ];
    }
}
