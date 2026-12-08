<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Untuk database lama (dibuat manual) yang belum punya indeks unik invoice.
     * Bila gagal karena ada invoice kembar, ubah dulu invoice yang kembar secara manual.
     */
    public function up(): void
    {
        if (! Schema::hasIndex('transactions', ['invoice_number'], 'unique')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->unique('invoice_number');
            });
        }
    }

    public function down(): void
    {
        // Indeks ini juga dibuat oleh migration create_transactions_table, jadi dibiarkan.
    }
};
