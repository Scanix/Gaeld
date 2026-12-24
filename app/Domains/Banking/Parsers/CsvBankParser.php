<?php

namespace App\Domains\Banking\Parsers;

use App\Domains\Banking\Enums\BankTransactionType;
use App\Domains\Banking\Parsers\Camt\CamtEntry;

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
     *                                                                                                       Zero-based column indices.
     */
    public function parse(string $content, array $mapping, string $delimiter = ',', string $defaultCurrency = 'CHF'): void
    {
        $this->entries = [];
        $lines = str_getcsv_lines($content, $delimiter);

        $headers = array_shift($lines) ?? [];
        $currencyColumn = $mapping['currency'] ?? $this->currencyColumn($headers);

        foreach ($lines as $index => $row) {
            if (empty(array_filter($row))) {
                continue;
            }

            $dateStr = trim($row[$mapping['date']] ?? '');
            $amountStr = trim($row[$mapping['amount']] ?? '');
            $description = isset($mapping['description']) ? trim($row[$mapping['description']] ?? '') : null;
            $reference = isset($mapping['reference']) ? trim($row[$mapping['reference']] ?? '') : null;

            if ($amountStr === '') {
                continue;
            }

            // Normalize amount: handle European format (1.234,56 → 1234.56)
            $amount = str_replace("'", '', $amountStr); // Swiss thousand separator
            $amount = str_replace(' ', '', $amount);
            if (str_contains($amount, ',') && str_contains($amount, '.')) {
                // 1.234,56 format
                $amount = str_replace('.', '', $amount);
                $amount = str_replace(',', '.', $amount);
            } elseif (str_contains($amount, ',')) {
                $amount = str_replace(',', '.', $amount);
            }

            $numericAmount = (float) $amount;
            $type = $numericAmount >= 0 ? BankTransactionType::Credit : BankTransactionType::Debit;
            $absAmount = (string) abs($numericAmount);

            // Parse date (try common formats)
            $date = $this->parseDate($dateStr);
            if ($date === null) {
                throw new \InvalidArgumentException(__('app.csv_invalid_date', ['row' => $index + 2]));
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
    fwrite($handle, $content);
    rewind($handle);

    while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
        $rows[] = $row;
    }

    fclose($handle);

    return $rows;
}
