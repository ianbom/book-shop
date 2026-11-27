<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LEGACY = ['topup_credit', 'order_payment', 'order_refund', 'admin_adjustment_credit', 'admin_adjustment_debit'];

    public function up(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $table): void {
            $table->enum('type', [...self::LEGACY, 'legacy_import_credit'])->change();
            $table->string('legacy_import_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        if (DB::table('wallet_transactions')->where('type', 'legacy_import_credit')->exists()) {
            throw new RuntimeException('Rollback ditolak: kredit saldo lama sudah tercatat.');
        }

        Schema::table('wallet_transactions', function (Blueprint $table): void {
            $table->dropUnique(['legacy_import_key']);
            $table->dropColumn('legacy_import_key');
            $table->enum('type', self::LEGACY)->change();
        });
    }
};
