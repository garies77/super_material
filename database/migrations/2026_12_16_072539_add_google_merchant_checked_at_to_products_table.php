<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Waktu terakhir data produk dicocokkan dengan Google (terkirim atau terbukti sama dengan kiriman terakhir).
     * Produk yang diubah setelah waktu ini tampil "Perlu update" di tabel admin.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->timestamp('google_merchant_checked_at')->nullable()->after('google_merchant_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('google_merchant_checked_at');
        });
    }
};
