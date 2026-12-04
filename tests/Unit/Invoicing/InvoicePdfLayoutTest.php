<?php

namespace Tests\Unit\Invoicing;

use App\Domains\Invoicing\Support\InvoicePdfLayout;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class InvoicePdfLayoutTest extends TestCase
{
    public function test_missing_layout_uses_template_defaults(): void
    {
        $layout = InvoicePdfLayout::fromArray(null);

        $this->assertTrue($layout->showLogo);
        $this->assertTrue($layout->showSenderName);
        $this->assertTrue($layout->showFooter);
        $this->assertNull($layout->titleSize);
        $this->assertNull($layout->recipientX);
    }

    #[TestWith([false, false])]
    #[TestWith(['0', false])]
    #[TestWith(['false', false])]
    #[TestWith([0, false])]
    #[TestWith([true, true])]
    #[TestWith(['1', true])]
    #[TestWith([null, true])]
    #[TestWith(['not-a-boolean', true])]
    public function test_visibility_flags_are_normalized(mixed $stored, bool $expected): void
    {
        $layout = InvoicePdfLayout::fromArray(['show_logo' => $stored, 'show_contact' => $stored]);

        $this->assertSame($expected, $layout->showLogo);
        $this->assertSame($expected, $layout->showContact);
    }

    public function test_numeric_values_are_read_as_floats_and_invalid_ones_are_ignored(): void
    {
        $layout = InvoicePdfLayout::fromArray([
            'title_size' => 18,
            'text_size' => '9.5',
            'logo_width' => null,
            'sender_x' => 'wide',
        ]);

        $this->assertSame(18.0, $layout->titleSize);
        $this->assertSame(9.5, $layout->textSize);
        $this->assertNull($layout->logoWidth);
        $this->assertNull($layout->senderX);
    }
}
