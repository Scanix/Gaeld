<?php

namespace App\Domains\Api\Resources;

use App\Domains\Accounting\Models\CostCenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CostCenter */
class CostCenterResource extends JsonResource
{
    /** @return array{id: string, code: string, name: string} */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'code' => $this->code,
            'name' => $this->name,
        ];
    }
}
