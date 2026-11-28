<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('voice_status')->nullable()->after('status');
            $table->string('voice_hold_reason')->nullable()->after('voice_status');
            $table->text('voice_call_note')->nullable()->after('voice_hold_reason');
            $table->string('voice_external_id')->nullable()->after('voice_call_note');
            $table->string('shipping_thana')->nullable()->after('customer_district');
            $table->string('shipping_zilla')->nullable()->after('shipping_thana');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn([
                'voice_status', 'voice_hold_reason', 'voice_call_note', 'voice_external_id',
                'shipping_thana', 'shipping_zilla',
            ]);
        });
    }
};
