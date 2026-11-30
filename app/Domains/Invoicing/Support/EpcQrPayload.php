<?php

namespace App\Domains\Invoicing\Support;

/**
 * Builds the payload for an EPC QR code ("GiroCode"), the European Payments
 * Council standard for SEPA credit transfers (EPC069-12, version 002).
 *
 * The code is only valid for EUR transfers to an IBAN in the SEPA area.
 */
final class EpcQrPayload
{
    /** ISO 3166 country codes of SEPA scheme members. */
    private const SEPA_COUNTRIES = [
        'AD', 'AT', 'BE', 'BG', 'CH', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GB', 'GI', 'GR',
        'HR', 'HU', 'IE', 'IS', 'IT', 'LI', 'LT', 'LU', 'LV', 'MC', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO',
        'SE', 'SI', 'SK', 'SM', 'VA',
    ];

    private const MAX_NAME_LENGTH = 70;

    private const MAX_REMITTANCE_LENGTH = 140;

    private const MAX_AMOUNT = '999999999.99';

    /** @param  numeric-string  $amount */
    public static function supports(string $iban, string $currency, string $amount): bool
    {
        $iban = self::normalizeIban($iban);

        return strtoupper($currency) === 'EUR'
            && in_array(substr($iban, 0, 2), self::SEPA_COUNTRIES, true)
            && bccomp($amount, '0.01', 2) >= 0
            && bccomp($amount, self::MAX_AMOUNT, 2) <= 0;
    }

    /**
     * An ISO 11649 creditor reference ("RF…") is sent as structured
     * remittance; any other text is sent as unstructured remittance.
     *
     * @param  numeric-string  $amount
     */
    public static function build(string $beneficiaryName, string $iban, ?string $bic, string $amount, string $remittance): string
    {
        $remittance = trim($remittance);
        $isCreditorReference = (bool) preg_match('/^RF\d{2}[A-Z0-9]{1,21}$/', strtoupper(str_replace(' ', '', $remittance)));

        return implode("\n", [
            'BCD',
            '002',
            '1',
            'SCT',
            strtoupper(trim((string) $bic)),
            mb_substr(trim($beneficiaryName), 0, self::MAX_NAME_LENGTH),
            self::normalizeIban($iban),
            'EUR'.bcadd($amount, '0', 2),
            '',
            $isCreditorReference ? strtoupper(str_replace(' ', '', $remittance)) : '',
            $isCreditorReference ? '' : mb_substr($remittance, 0, self::MAX_REMITTANCE_LENGTH),
        ]);
    }

    private static function normalizeIban(string $iban): string
    {
        return strtoupper(preg_replace('/\s+/', '', $iban) ?? '');
    }
}
