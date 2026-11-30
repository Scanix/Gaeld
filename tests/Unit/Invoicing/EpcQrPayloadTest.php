<?php

namespace Tests\Unit\Invoicing;

use App\Domains\Invoicing\Support\EpcQrPayload;
use PHPUnit\Framework\TestCase;

class EpcQrPayloadTest extends TestCase
{
    public function test_supports_eur_transfers_to_sepa_ibans_only(): void
    {
        $this->assertTrue(EpcQrPayload::supports('LT12 3250 0123 4567 8901', 'EUR', '150.00'));
        $this->assertTrue(EpcQrPayload::supports('DE89370400440532013000', 'eur', '0.01'));

        $this->assertFalse(EpcQrPayload::supports('LT123250012345678901', 'CHF', '150.00'));
        $this->assertFalse(EpcQrPayload::supports('US12345678901234567890', 'EUR', '150.00'));
        $this->assertFalse(EpcQrPayload::supports('DE89370400440532013000', 'EUR', '0.00'));
        $this->assertFalse(EpcQrPayload::supports('DE89370400440532013000', 'EUR', '-10.00'));
        $this->assertFalse(EpcQrPayload::supports('DE89370400440532013000', 'EUR', '1000000000.00'));
    }

    public function test_builds_an_unstructured_payload(): void
    {
        $payload = EpcQrPayload::build('This Matters GmbH', 'lt12 3250 0123 4567 8901', 'revolt21', '1234.5', 'Invoice INV-2026-001');

        $this->assertSame(implode("\n", [
            'BCD',
            '002',
            '1',
            'SCT',
            'REVOLT21',
            'This Matters GmbH',
            'LT123250012345678901',
            'EUR1234.50',
            '',
            '',
            'Invoice INV-2026-001',
        ]), $payload);
    }

    public function test_sends_creditor_references_as_structured_remittance(): void
    {
        $lines = explode("\n", EpcQrPayload::build('Acme', 'DE89370400440532013000', null, '10', 'RF18 5390 0754 7034'));

        $this->assertSame('', $lines[4]);
        $this->assertSame('RF18539007547034', $lines[9]);
        $this->assertSame('', $lines[10]);
    }

    public function test_truncates_name_and_remittance_to_the_standard_limits(): void
    {
        $lines = explode("\n", EpcQrPayload::build(str_repeat('N', 100), 'DE89370400440532013000', null, '10', str_repeat('R', 200)));

        $this->assertSame(70, mb_strlen($lines[5]));
        $this->assertSame(140, mb_strlen($lines[10]));
    }
}
