<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** utm_content membedakan posisi banner (atas/tengah/bawah) atau grup pelanggan dalam satu kampanye. */
    public function up(): void
    {
        Schema::table('click_events', function (Blueprint $table) {
            $table->string('utm_content')->nullable()->after('utm_campaign');
        });
    }

    public function down(): void
    {
        Schema::table('click_events', function (Blueprint $table) {
            $table->dropColumn('utm_content');
        });
    }
};
