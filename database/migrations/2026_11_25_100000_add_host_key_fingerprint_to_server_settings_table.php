<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_settings', function (Blueprint $table) {
            // TOFU pin of the server's SSH host key (SHA256:...), recorded after the
            // first successful connection. Null = not pinned yet.
            $table->string('host_key_fingerprint')->nullable()->after('is_reachable');
        });
    }

    public function down(): void
    {
        Schema::table('server_settings', function (Blueprint $table) {
            $table->dropColumn('host_key_fingerprint');
        });
    }
};
