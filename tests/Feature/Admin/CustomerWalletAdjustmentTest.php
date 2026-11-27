<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Admin\CustomerWalletAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomerWalletAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_credit_and_debit_are_exact_and_audited_in_customer_history(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => UserRole::Admin])->save();
        $customer = User::factory()->create();
        $url = route('admin.customers.wallet.adjust', $customer);

        $this->actingAs($admin)->patch($url, ['direction' => 'credit', 'amount' => '100.35', 'reason' => 'Koreksi transfer'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($admin)->patch($url, ['direction' => 'debit', 'amount' => '0.25', 'reason' => 'Koreksi kelebihan'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('100.10', $customer->wallet()->firstOrFail()->balance);
        $this->assertDatabaseHas('wallet_transactions', [
            'created_by' => $admin->id, 'type' => 'admin_adjustment_credit', 'direction' => 'credit',
            'amount' => '100.35', 'balance_before' => '0.00', 'balance_after' => '100.35', 'note' => 'Koreksi transfer',
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'created_by' => $admin->id, 'type' => 'admin_adjustment_debit', 'direction' => 'debit',
            'amount' => '0.25', 'balance_before' => '100.35', 'balance_after' => '100.10', 'note' => 'Koreksi kelebihan',
        ]);
        $this->assertNotNull($customer->wallet->transactions()->first()->created_at);
        $this->get(route('admin.customers.show', $customer))->assertInertia(fn (Assert $page) => $page
            ->has('transactions.data', 2)
            ->where('transactions.data.0.creator.id', $admin->id)
            ->where('transactions.data.0.note', 'Koreksi kelebihan')
            ->where('transactions.data.0.balance_after', '100.10'));

        $this->patch($url, ['direction' => 'debit', 'amount' => '100.10', 'reason' => 'Nolkan saldo'])->assertSessionHasNoErrors();
        $this->assertSame('0.00', $customer->wallet()->firstOrFail()->balance);
    }

    public function test_invalid_input_insufficient_balance_and_overflow_leave_no_audit_or_balance_change(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => UserRole::Admin])->save();
        $customer = User::factory()->create();
        $wallet = Wallet::create(['user_id' => $customer->id, 'balance' => '1.00']);
        $this->actingAs($admin);
        $url = route('admin.customers.wallet.adjust', $customer);
        foreach (['0', '-1', '1.001', '1e2', '1,000', '10000000000000', 'NaN'] as $amount) {
            $this->patch($url, ['direction' => 'credit', 'amount' => $amount, 'reason' => 'Koreksi'])->assertSessionHasErrors('amount');
        }
        $this->patch($url, ['direction' => 'debit', 'amount' => '1.01', 'reason' => 'Koreksi'])->assertSessionHasErrors('amount');
        $this->patch($url, ['direction' => 'credit', 'amount' => '9999999999999.99', 'reason' => 'Koreksi'])->assertSessionHasErrors('amount');
        $this->patch($url, ['direction' => 'credit', 'amount' => '1', 'reason' => '   '])->assertSessionHasErrors('reason');
        $this->patch($url, ['direction' => 'set', 'amount' => '1', 'reason' => 'Koreksi'])->assertSessionHasErrors('direction');
        $this->assertSame('1.00', $wallet->refresh()->balance);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_only_admin_can_adjust_active_customers(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => UserRole::Admin])->save();
        $customer = User::factory()->create();
        $data = ['direction' => 'credit', 'amount' => '1', 'reason' => 'Koreksi'];
        $this->patch(route('admin.customers.wallet.adjust', $customer), $data)->assertRedirect(route('login'));
        $this->actingAs($customer)->patch(route('admin.customers.wallet.adjust', $customer), $data)->assertForbidden();
        $this->actingAs($admin)->patch(route('admin.customers.wallet.adjust', $admin), $data)->assertNotFound();
        $customer->delete();
        $this->patch(route('admin.customers.wallet.adjust', $customer), $data)->assertNotFound();
        $this->assertDatabaseCount('wallets', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_failed_audit_rolls_back_wallet_creation(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['role' => UserRole::Admin])->save();
        $customer = User::factory()->create();
        WalletTransaction::creating(fn () => throw new \RuntimeException('Audit unavailable'));

        try {
            app(CustomerWalletAdjustmentService::class)->adjust($customer, [
                'direction' => 'credit', 'amount' => '1.23', 'reason' => 'Koreksi',
            ], $admin);
            $this->fail('Expected the audit write to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Audit unavailable', $exception->getMessage());
        } finally {
            WalletTransaction::flushEventListeners();
        }

        $this->assertDatabaseCount('wallets', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }
}
