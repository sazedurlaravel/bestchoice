<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courier_settings', function (Blueprint $table): void {
            $table->text('merchant_id')->nullable()->after('secret_key');
            $table->json('meta')->nullable()->after('merchant_id');
        });
    }

    public function down(): void
    {
        Schema::table('courier_settings', function (Blueprint $table): void {
            $table->dropColumn(['merchant_id', 'meta']);
        });
    }
};
