<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courier_settings', function (Blueprint $table): void {
            // Pathao needs a 4th encrypted credential slot (its merchant password, alongside
            // client_id/client_secret/username already covered by api_key/secret_key/merchant_id).
            $table->text('auxiliary_secret')->nullable()->after('merchant_id');
            // Caches the OAuth access/refresh token issued by Pathao so we don't re-authenticate
            // on every API call. Kept separate from `meta` (which is not encrypted) because a
            // bearer token is itself a credential.
            $table->text('token_cache')->nullable()->after('meta');
        });
    }

    public function down(): void
    {
        Schema::table('courier_settings', function (Blueprint $table): void {
            $table->dropColumn(['auxiliary_secret', 'token_cache']);
        });
    }
};
