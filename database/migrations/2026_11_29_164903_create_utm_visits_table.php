<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Kunjungan halaman yang membawa utm_source: penyebut CTR kampanye. Tanpa IP dan tanpa query string lain. */
    public function up(): void
    {
        Schema::create('utm_visits', function (Blueprint $table) {
            $table->id();
            $table->string('utm_source');
            $table->string('utm_medium')->nullable();
            $table->string('utm_campaign')->nullable();
            $table->string('utm_content')->nullable();
            $table->string('page_path', 2000);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_agent', 120)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('utm_visits');
    }
};
