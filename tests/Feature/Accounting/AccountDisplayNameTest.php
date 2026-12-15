<?php

namespace Tests\Feature\Accounting;

use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Support\AccountDisplayName;
use Tests\TestCase;

class AccountDisplayNameTest extends TestCase
{
    public function test_custom_labels_survive_code_overlap_and_language_changes(): void
    {
        $account = new Account(['code' => '1000', 'name' => 'Shop counter']);
        foreach (['en' => 'Cash', 'fr' => 'Caisse', 'de' => 'Kasse', 'it' => 'Cassa'] as $locale => $expected) {
            app()->setLocale($locale);
            $this->assertSame('Shop counter', $account->display_name);
            $this->assertSame('Shop counter', $account->toArray()['display_name']);
            $this->assertSame($expected, AccountDisplayName::for('1000', 'Cash'));
            $this->assertSame($expected, AccountDisplayName::for('1000'));
            $this->assertSame('Clearing EUR', AccountDisplayName::for('99000', 'Clearing EUR'));
            $this->assertSame('99000', AccountDisplayName::for('99000'));
        }
    }
}
