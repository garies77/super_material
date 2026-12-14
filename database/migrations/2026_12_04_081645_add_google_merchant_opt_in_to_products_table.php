<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Produk dikirim ke Google Merchant Center hanya setelah admin menandainya siap,
     * dan hash data terakhir yang terkirim dipakai untuk melewati pengiriman ulang yang isinya sama.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('google_merchant_enabled')->default(false)->after('google_merchant_offer_ids');
            $table->string('google_merchant_payload_hash', 64)->nullable()->after('google_merchant_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['google_merchant_enabled', 'google_merchant_payload_hash']);
        });
    }
};
