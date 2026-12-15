<?php

namespace Tests\Feature\Expenses;

use App\Domains\Expenses\Models\Expense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Tests\Traits\WithAuthenticatedOrganization;

class ExpenseReceiptTest extends TestCase
{
    use RefreshDatabase, WithAuthenticatedOrganization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        Storage::fake('local');
    }

    private function createExpense(?UploadedFile $receipt = null): Expense
    {
        $fields = [
            'category' => 'Software and Subscriptions',
            'amount' => 45,
            'description' => 'Subscription',
            'date' => today()->toDateString(),
        ];
        if ($receipt !== null) {
            $fields['receipt'] = $receipt;
        }

        $this->actAsOrg()->post(route('expenses.store'), $fields)
            ->assertSessionHasNoErrors()->assertRedirect();

        return Expense::query()->where('organization_id', $this->org->id)->sole();
    }

    private function assertReceiptMatches(Expense $expense, UploadedFile $receipt): void
    {
        $this->assertNotEmpty($expense->refresh()->receipt_path);
        Storage::disk('local')->assertExists($expense->receipt_path);
        $this->actAsOrg()->get(route('expenses.receipt.download', $expense))
            ->assertOk()->assertDownload()->assertStreamedContent($receipt->get());
    }

    public function test_replacing_a_receipt_keeps_the_new_file_and_removes_the_previous_one(): void
    {
        $original = UploadedFile::fake()->image('receipt.png', 16, 16);
        $expense = $this->createExpense($original);
        $this->assertReceiptMatches($expense, $original);
        $oldPath = $expense->receipt_path;

        $replacement = UploadedFile::fake()->image('receipt.png', 32, 32);
        $this->actAsOrg()->put(route('expenses.update', $expense), ['receipt' => $replacement])
            ->assertSessionHasNoErrors()->assertRedirect(route('expenses.show', $expense));

        $this->assertReceiptMatches($expense, $replacement);
        $this->assertNotSame($oldPath, $expense->receipt_path);
        Storage::disk('local')->assertMissing($oldPath);
    }

    public function test_an_expense_can_receive_a_first_receipt_and_another_after_removal(): void
    {
        $expense = $this->createExpense();
        $this->assertNull($expense->receipt_path);
        $first = UploadedFile::fake()->image('first.png');

        $this->actAsOrg()->put(route('expenses.update', $expense), ['receipt' => $first])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertReceiptMatches($expense, $first);
        $path = $expense->receipt_path;

        $this->actAsOrg()->delete(route('expenses.receipt.remove', $expense))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($expense->refresh()->receipt_path);
        Storage::disk('local')->assertMissing($path);
        $this->actAsOrg()->getJson(route('expenses.receipt.download', $expense))->assertNotFound();

        $second = UploadedFile::fake()->image('second.jpg');
        $this->actAsOrg()->put(route('expenses.update', $expense), ['receipt' => $second])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertReceiptMatches($expense, $second);
    }

    public function test_editing_an_expense_without_a_file_preserves_the_receipt(): void
    {
        $receipt = UploadedFile::fake()->image('receipt.png');
        $expense = $this->createExpense($receipt);
        $path = $expense->receipt_path;

        $this->actAsOrg()->put(route('expenses.update', $expense), ['description' => 'Updated'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('Updated', $expense->refresh()->description);
        $this->assertSame($path, $expense->receipt_path);
        $this->assertReceiptMatches($expense, $receipt);
    }

    public function test_rejected_replacement_preserves_the_original_receipt(): void
    {
        $receipt = UploadedFile::fake()->image('receipt.png');
        $expense = $this->createExpense($receipt);
        $path = $expense->receipt_path;

        $this->actAsOrg()->put(route('expenses.update', $expense), [
            'receipt' => UploadedFile::fake()->createWithContent('invalid.txt', 'Invalid receipt'),
        ])->assertSessionHasErrors('receipt');

        $this->assertSame($path, $expense->refresh()->receipt_path);
        $this->assertReceiptMatches($expense, $receipt);
    }
}
