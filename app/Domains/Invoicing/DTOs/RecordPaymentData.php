<?php

namespace App\Domains\Invoicing\DTOs;

use App\Domains\Invoicing\Enums\PaymentMethod;
use App\Support\MapsToSnakeCase;
use App\Support\ValidatesFromArray;

/**
 * DTO for recording a payment against an invoice.
 *
 * Accounting offsets (PaymentMethod::Compensation) either match an existing
 * ledger line ($transactionLineId) or create a new offset entry against
 * $counterAccountId.
 */
readonly class RecordPaymentData
{
    use MapsToSnakeCase;
    use ValidatesFromArray;

    public const COMPENSATION_MATCH = 'match';

    public const COMPENSATION_CREATE = 'create';

    public function __construct(
        public string $amount,
        public string $paymentDate,
        public PaymentMethod $paymentMethod,
        public ?string $reference,
        public ?string $bankAccountCode = null,
        public ?string $compensationMode = null,
        public ?int $transactionLineId = null,
        public ?int $counterAccountId = null,
        public ?string $description = null,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        self::assertRequired($data, ['amount', 'payment_date', 'payment_method']);

        return new self(
            amount: (string) $data['amount'],
            paymentDate: $data['payment_date'],
            paymentMethod: PaymentMethod::from($data['payment_method']),
            reference: $data['reference'] ?? null,
            bankAccountCode: $data['bank_account_code'] ?? null,
            compensationMode: $data['compensation_mode'] ?? null,
            transactionLineId: isset($data['transaction_line_id']) ? (int) $data['transaction_line_id'] : null,
            counterAccountId: isset($data['counter_account_id']) ? (int) $data['counter_account_id'] : null,
            description: $data['description'] ?? null,
        );
    }

    public function matchesExistingEntry(): bool
    {
        return $this->paymentMethod->isCompensation() && $this->compensationMode === self::COMPENSATION_MATCH;
    }
}
