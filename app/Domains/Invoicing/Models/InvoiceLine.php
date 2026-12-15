<?php

namespace App\Domains\Invoicing\Models;

use App\Domains\Accounting\Models\CostCenter;
use App\Domains\Accounting\Models\VatRate;
use App\Domains\Invoicing\Enums\InvoiceLineType;
use App\Domains\Invoicing\Enums\InvoiceLineUnit;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Single line item on an invoice (description, quantity, unit price, VAT).
 *
 * @property int $id
 * @property string $invoice_id
 * @property InvoiceLineType $type
 * @property string|null $description
 * @property string $quantity
 * @property InvoiceLineUnit|null $unit
 * @property string $unit_price
 * @property string $discount_percent
 * @property string $amount
 * @property string|null $discount_type
 * @property string|null $vat_rate_id
 * @property int|null $cost_center_id
 * @property int|null $issued_cost_center_id
 * @property string|null $vat_amount
 * @property int $sort_order
 * @property-read Invoice $invoice
 * @property-read VatRate|null $vatRate
 */
class InvoiceLine extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $hidden = ['issued_cost_center_id', 'cost_center_id'];

    protected $fillable = [
        'invoice_id',
        'type',
        'discount_type',
        'description',
        'quantity',
        'unit',
        'unit_price',
        'discount_percent',
        'amount',
        'vat_rate_id',
        'cost_center_id',
        'vat_amount',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'type' => InvoiceLineType::class,
            'cost_center_id' => 'integer',
            'issued_cost_center_id' => 'integer',
            'quantity' => 'decimal:2',
            'unit' => InvoiceLineUnit::class,
            'unit_price' => 'decimal:2',
            'discount_percent' => 'decimal:2',
            'amount' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<VatRate, $this> */
    public function vatRate(): BelongsTo
    {
        return $this->belongsTo(VatRate::class);
    }

    /** @return BelongsTo<CostCenter, $this> */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }

    public function calculateAndSave(): void
    {
        if (! $this->type->hasAmount()) {
            $this->quantity = '0.00';
            $this->unit_price = '0.00';
            $this->discount_percent = '0.00';
            $this->amount = '0.00';
            $this->vat_amount = '0.00';
            $this->vat_rate_id = null;
            $this->cost_center_id = null;
            $this->save();

            return;
        }

        $this->amount = self::netAmount(
            (string) $this->quantity,
            (string) $this->unit_price,
            $this->type === InvoiceLineType::Item ? (string) ($this->discount_percent ?? '0') : '0',
        );

        if ($this->vatRate) {
            $this->vat_amount = Money::percentage($this->amount, (string) $this->vatRate->rate);
        }

        $this->save();
    }

    /**
     * Line amount after the per-line discount, rounded half-up to 2 decimals.
     *
     * @return numeric-string
     */
    public static function netAmount(string $quantity, string $unitPrice, string $discountPercent = '0'): string
    {
        if (Money::isZero($discountPercent)) {
            // Unchanged legacy behaviour for undiscounted lines.
            return Money::multiply2($quantity, $unitPrice);
        }

        return Money::percentage(
            Money::multiply($quantity, $unitPrice),
            Money::subtract('100', $discountPercent),
        );
    }

    /**
     * Gross line amount (quantity × unit price) before the per-line discount.
     *
     * @return numeric-string
     */
    public function grossAmount(): string
    {
        return Money::multiply2((string) $this->quantity, (string) $this->unit_price);
    }

    public function hasLineDiscount(): bool
    {
        return $this->type === InvoiceLineType::Item && Money::isPositive((string) $this->discount_percent);
    }
}
