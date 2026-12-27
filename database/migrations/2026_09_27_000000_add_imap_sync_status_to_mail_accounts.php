<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table): void {
            $table->string('sync_status')->default('idle');
            $table->string('sync_error')->nullable();
            $table->timestamp('last_sync_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table): void {
            $table->dropColumn(['sync_status', 'sync_error', 'last_sync_requested_at']);
        });
    }
};
