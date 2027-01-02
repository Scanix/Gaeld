<?php

namespace App\Domains\Contacts\DTOs;

use App\Support\AddressData;
use App\Support\ValidatesFromArray;

/**
 * DTO for creating a new unified contact record.
 */
readonly class CreateContactData
{
    use ValidatesFromArray;

    public function __construct(
        public string $organizationId,
        public string $name,
        public ?string $type = 'organization',
        public ?AddressData $addressData = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $vatNumber = null,
        public ?string $defaultExpenseCategory = null,
        public ?string $currency = null,
        public ?string $iban = null,
        public ?string $bic = null,
        public ?string $paymentTerms = null,
        public ?string $internalNotes = null,
        public ?string $notes = null,
        public ?string $salutation = null,
        public ?string $countryName = null,
        public ?int $defaultBankAccountId = null,
        public ?int $defaultCostCenterId = null,
        public ?string $customerNumber = null,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        self::assertRequired($data, ['organization_id', 'name']);

        return new self(
            organizationId: $data['organization_id'],
            name: $data['name'],
            type: $data['type'] ?? 'organization',
            addressData: AddressData::fromArray($data),
            email: $data['email'] ?? null,
            phone: $data['phone'] ?? null,
            vatNumber: $data['vat_number'] ?? null,
            defaultExpenseCategory: $data['default_expense_category'] ?? null,
            currency: $data['currency'] ?? null,
            iban: $data['iban'] ?? null,
            bic: $data['bic'] ?? null,
            paymentTerms: $data['payment_terms'] ?? null,
            internalNotes: $data['internal_notes'] ?? null,
            notes: $data['notes'] ?? null,
            salutation: $data['salutation'] ?? null,
            countryName: $data['country_name'] ?? null,
            defaultBankAccountId: filled($data['default_bank_account_id'] ?? null) ? (int) $data['default_bank_account_id'] : null,
            defaultCostCenterId: filled($data['default_cost_center_id'] ?? null) ? (int) $data['default_cost_center_id'] : null,
            customerNumber: $data['customer_number'] ?? null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'organization_id' => $this->organizationId,
            'name' => $this->name,
            'customer_number' => $this->customerNumber,
            'salutation' => $this->salutation,
            'country_name' => $this->countryName,
            'type' => $this->type,
            'email' => $this->email,
            'phone' => $this->phone,
            'vat_number' => $this->vatNumber,
            'default_expense_category' => $this->defaultExpenseCategory,
            'currency' => $this->currency,
            'iban' => $this->iban,
            'bic' => $this->bic,
            'payment_terms' => $this->paymentTerms,
            'default_bank_account_id' => $this->defaultBankAccountId,
            'default_cost_center_id' => $this->defaultCostCenterId,
            'internal_notes' => $this->internalNotes,
            'notes' => $this->notes ? ['default' => $this->notes] : null,
        ] + ($this->addressData?->toArray() ?? AddressData::empty()->toArray());
    }
}
