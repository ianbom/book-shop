<?php

namespace App\Services\Admin;

use App\Enums\UserRole;
use App\Enums\WalletTransactionDirection;
use App\Enums\WalletTransactionType;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Support\OrderImportMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerWalletAdjustmentService
{
    /** @param array{direction: string, amount: string, reason: string} $data */
    public function adjust(User $customer, array $data, User $admin): WalletTransaction
    {
        $amount = OrderImportMoney::cents($data['amount']);
        if ($amount === 0) {
            throw ValidationException::withMessages(['amount' => 'Nominal harus lebih dari nol.']);
        }

        return DB::transaction(function () use ($customer, $data, $admin, $amount): WalletTransaction {
            $customer = User::query()->lockForUpdate()->findOrFail($customer->id);
            abort_unless($customer->role === UserRole::Customer, 404);
            $wallet = Wallet::query()->firstOrCreate(['user_id' => $customer->id]);
            $wallet = Wallet::query()->lockForUpdate()->findOrFail($wallet->id);
            $before = OrderImportMoney::cents($wallet->balance);
            $direction = WalletTransactionDirection::from($data['direction']);
            if ($direction === WalletTransactionDirection::Debit && $amount > $before) {
                throw ValidationException::withMessages(['amount' => 'Saldo customer tidak mencukupi.']);
            }
            $after = $direction === WalletTransactionDirection::Credit
                ? OrderImportMoney::add($before, $amount)
                : $before - $amount;
            $wallet->update(['balance' => OrderImportMoney::decimal($after)]);

            return $wallet->transactions()->create([
                'created_by' => $admin->id,
                'type' => $direction === WalletTransactionDirection::Credit
                    ? WalletTransactionType::AdminAdjustmentCredit
                    : WalletTransactionType::AdminAdjustmentDebit,
                'direction' => $direction,
                'amount' => OrderImportMoney::decimal($amount),
                'balance_before' => OrderImportMoney::decimal($before),
                'balance_after' => OrderImportMoney::decimal($after),
                'note' => $data['reason'],
                'created_at' => now(),
            ]);
        }, 3);
    }
}
