<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Harga produk di tiap marketplace untuk perbandingan harga: {sales_channel_id: rupiah}.
     * Varian menyimpan harganya sendiri; kolom di products dipakai produk tanpa varian.
     */
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->json('channel_prices')->nullable()->after('reference_price');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->json('channel_prices')->nullable()->after('price_max');
            $table->date('channel_prices_checked_at')->nullable()->after('channel_prices');
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('channel_prices');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['channel_prices', 'channel_prices_checked_at']);
        });
    }
};
