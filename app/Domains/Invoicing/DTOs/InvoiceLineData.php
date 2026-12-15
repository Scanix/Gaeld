<?php

namespace App\Domains\Invoicing\DTOs;

use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Support\MapsToSnakeCase;
use App\Support\ValidatesFromArray;

/**
 * DTO for a single line item on an invoice.
 */
readonly class InvoiceLineData
{
    use MapsToSnakeCase {
        toArray as private attributes;
    }
    use ValidatesFromArray;

    public function __construct(
        public string $description,
        public string $quantity,
        public string $unitPrice,
        public InvoiceLineType $type = InvoiceLineType::Item,
        public ?string $discountType = null,
        public ?string $vatRateId = null,
        public ?int $sortOrder = null,
        public string $discountPercent = '0',
        public ?string $unit = null,
        public ?string $costCenterId = null,
        public ?int $id = null,
        public bool $hasCostCenterId = false,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        self::assertRequired($data, ['description', 'quantity', 'unit_price']);

        return new self(
            description: $data['description'],
            quantity: $data['quantity'],
            unitPrice: $data['unit_price'],
            type: InvoiceLineType::tryFrom($data['type'] ?? 'item') ?? InvoiceLineType::Item,
            discountType: $data['discount_type'] ?? null,
            vatRateId: blank($data['vat_rate_id'] ?? null) ? null : (string) $data['vat_rate_id'],
            sortOrder: $data['sort_order'] ?? null,
            discountPercent: blank($data['discount_percent'] ?? null) ? '0' : (string) $data['discount_percent'],
            unit: blank($data['unit'] ?? null) ? null : (string) $data['unit'],
            costCenterId: isset($data['cost_center_id']) ? (string) $data['cost_center_id'] : null,
            id: isset($data['id']) ? (int) $data['id'] : null,
            hasCostCenterId: array_key_exists('cost_center_id', $data),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $attributes = $this->attributes();
        unset($attributes['has_cost_center_id']);
        if ($this->id === null) {
            unset($attributes['id']);
        }
        if (! $this->hasCostCenterId && $this->costCenterId === null) {
            unset($attributes['cost_center_id']);
        }

        return $attributes;
    }
}
