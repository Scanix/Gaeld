<?php

namespace App\Domains\Accounting\DTOs;

use App\Support\MapsToSnakeCase;
use App\Support\ValidatesFromArray;

/**
 * Value object representing a single debit/credit line in a journal entry.
 *
 * Amounts are always strings (bcmath-compatible). Callers must pass
 * string values; use '0' instead of integer 0.
 */
readonly class JournalLineData
{
    use MapsToSnakeCase {
        toArray as private attributes;
    }
    use ValidatesFromArray;

    public function __construct(
        public string $accountId,
        public string $debit,
        public string $credit,
        public ?string $description = null,
        public ?string $costCenterId = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $attributes = $this->attributes();
        if ($this->costCenterId === null) {
            unset($attributes['cost_center_id']);
        }

        return $attributes;
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        self::assertRequired($data, ['account_id', 'debit', 'credit']);

        return new self(
            accountId: (string) $data['account_id'],
            debit: (string) $data['debit'],
            credit: (string) $data['credit'],
            description: $data['description'] ?? null,
            costCenterId: isset($data['cost_center_id']) ? (string) $data['cost_center_id'] : null,
        );
    }
}
