<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Lewati bila tabel sudah ada (database Laragon lama yang dibuat manual)
        if (Schema::hasTable('product_likes')) {
            return;
        }

        Schema::create('product_likes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('locations')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->unique(['user_id', 'product_id', 'location_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_likes');
    }
};
