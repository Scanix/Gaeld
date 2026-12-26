<?php

namespace App\Domains\Banking\Parsers;

use App\Domains\Banking\Enums\BankTransactionType;
use App\Domains\Banking\Parsers\Camt\CamtEntry;
use App\Support\Money;
use InvalidArgumentException;

/**
 * Parses CSV bank statement files into CamtEntry DTOs.
 *
 * Supports user-defined column mapping for maximum compatibility
 * with different bank CSV export formats.
 */
class CsvBankParser
{
    /** @var CamtEntry[] */
    private array $entries = [];

    // ──────────────────────────────────────────────────────────────
    //  Parsing
    // ──────────────────────────────────────────────────────────────

    /**
     * Parse CSV content with the given column mapping.
     *
     * @param  array{date: int, amount: int, description: ?int, reference: ?int, currency?: ?int}  $mapping
     */
    public function parse(string $content, array $mapping, string $delimiter = ',', string $defaultCurrency = 'CHF'): void
    {
        $this->entries = [];
        $lines = str_getcsv_lines($content, $delimiter);

        $headers = array_shift($lines) ?? [];
        $currencyColumn = $mapping['currency'] ?? $this->currencyColumn($headers);

        foreach ($lines as $index => $row) {
            if (! array_filter($row, static fn ($value) => trim((string) $value) !== '')) {
                continue;
            }

            $dateStr = trim($row[$mapping['date']] ?? '');
            $amountStr = trim($row[$mapping['amount']] ?? '');
            $description = isset($mapping['description']) ? trim($row[$mapping['description']] ?? '') : null;
            $reference = isset($mapping['reference']) ? trim($row[$mapping['reference']] ?? '') : null;

            $amount = $this->parseAmount($amountStr);
            if ($amount === null) {
                throw new InvalidArgumentException(__('app.csv_invalid_amount', ['row' => $index + 2]));
            }
            $type = Money::compare($amount, '0') < 0 ? BankTransactionType::Debit : BankTransactionType::Credit;
            // Import hashes use the historical unpadded amount, e.g. 100 or 12.5.
            $absAmount = rtrim(rtrim(Money::absoluteAmount($amount), '0'), '.');

            $date = $this->parseDate($dateStr);
            if ($date === null) {
                throw new InvalidArgumentException(__('app.csv_invalid_date', ['row' => $index + 2]));
            }

            $this->entries[] = new CamtEntry(
                date: $date,
                amount: $absAmount,
                currency: $currencyColumn === null ? strtoupper($defaultCurrency) : strtoupper(trim($row[$currencyColumn] ?? '')),
                type: $type,
                reference: $reference,
                description: $description,
                iban: null,
                debtorName: null,
                creditorName: null,
                endToEndId: null,
            );
        }
    }

    /** @return CamtEntry[] */
    public function getEntries(): array
    {
        return $this->entries;
    }

    // ──────────────────────────────────────────────────────────────
    //  Helpers
    // ──────────────────────────────────────────────────────────────

    /**
     * Read headers from the first row of a CSV.
     *
     * @return string[]
     */
    public static function readHeaders(string $content, string $delimiter = ','): array
    {
        $lines = str_getcsv_lines($content, $delimiter);

        return $lines[0] ?? [];
    }

    /** @param  array<int, string|null>  $headers */
    private function currencyColumn(array $headers): ?int
    {
        foreach ($headers as $index => $header) {
            $name = mb_strtolower(trim((string) $header));
            if (in_array($name, ['currency', 'ccy', 'währung', 'devise', 'moneta'], true)) {
                return $index;
            }
        }

        return null;
    }

    private function parseAmount(string $value): ?string
    {
        // Keep whole groups only and reject ambiguous or malformed separators.
        $value = str_replace(["\u{00A0}", "\u{202F}", '’'], [' ', ' ', "'"], $value);
        if (preg_match('/^[+-]?\d{1,3}(?:,\d{3})+\.\d{1,2}$/D', $value)) {
            $value = str_replace(',', '', $value);
        } elseif (preg_match('/^[+-]?\d{1,3}(?:\.\d{3})+,\d{1,2}$/D', $value)) {
            $value = str_replace('.', '', $value);
        } elseif (preg_match("/^[+-]?\d{1,3}([' ])\d{3}(?:\\1\d{3})*(?:[.,]\d{1,2})?$/D", $value)) {
            $value = str_replace(["'", ' '], '', $value);
        }

        return preg_match('/^[+-]?\d{1,13}(?:[.,]\d{1,2})?$/D', $value)
            ? str_replace(',', '.', $value)
            : null;
    }

    private function parseDate(string $dateStr): ?string
    {
        // Keep the bank's booking day, including for timestamps close to midnight.
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d+)?)?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)?)?$/D', $dateStr, $m)) {
            [, $year, $month, $day] = $m;
        } elseif (preg_match('#^(\d{1,2})[./](\d{1,2})[./](\d{4})$#D', $dateStr, $m)) {
            [, $day, $month, $year] = $m;
        } else {
            return null;
        }

        return checkdate((int) $month, (int) $day, (int) $year)
            ? sprintf('%04d-%02d-%02d', $year, $month, $day)
            : null;
    }
}

/**
 * Parse CSV content into rows, handling quoted fields properly.
 *
 * @return array<int, string[]>
 */
function str_getcsv_lines(string $content, string $delimiter = ','): array
{
    $rows = [];
    $handle = fopen('php://temp', 'r+');
    // Strip the UTF-8 signature before interpreting a quoted first field.
    fwrite($handle, str_starts_with($content, "\u{FEFF}") ? substr($content, 3) : $content);
    rewind($handle);

    while (($row = fgetcsv($handle, 0, $delimiter, escape: '')) !== false) {
        $rows[] = $row;
    }

    fclose($handle);

    return $rows;
}
