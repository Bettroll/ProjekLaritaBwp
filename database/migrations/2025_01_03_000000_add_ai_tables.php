<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Waktu like dicatat agar tren favorit bisa dihitung
        if (! Schema::hasColumn('product_likes', 'created_at')) {
            Schema::table('product_likes', function (Blueprint $table) {
                $table->timestamp('created_at')->nullable()->useCurrent();
            });
        }

        // Sisa stok per roti per cabang setiap hari
        // (sengaja tanpa foreign key, karena tipe kolom tabel lama dibuat manual)
        Schema::create('stock_snapshots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('location_id');
            $table->unsignedBigInteger('product_id');
            $table->date('snapshot_date');
            $table->integer('stock_left');
            $table->integer('sold_qty')->default(0);
            $table->timestamps();
            $table->unique(['location_id', 'product_id', 'snapshot_date']);
        });

        // Hasil prediksi AI
        Schema::create('stock_forecasts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('location_id');
            $table->unsignedBigInteger('product_id');
            $table->date('forecast_date');
            $table->integer('baseline_qty');
            $table->integer('predicted_qty');
            $table->integer('current_stock');
            $table->integer('restock_qty')->default(0);
            $table->enum('status', ['menipis', 'aman', 'berlebih']);
            $table->boolean('suggest_voucher')->default(false);
            $table->unsignedTinyInteger('voucher_discount')->nullable();
            $table->text('reason')->nullable();
            $table->string('source', 20)->default('baseline'); // gemini | baseline
            $table->timestamps();
            $table->unique(['location_id', 'product_id', 'forecast_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_forecasts');
        Schema::dropIfExists('stock_snapshots');
        // Kolom product_likes.created_at sengaja dibiarkan (juga dibuat oleh create_product_likes_table)
    }
};
