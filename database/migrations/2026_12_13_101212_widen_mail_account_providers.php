<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Allow POP3 and OAuth sign-in providers. On SQLite this rebuilds the table, which also
     * restores the provider check constraint that the ADR-004 rebuild dropped.
     */
    public function up(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table): void {
            $table->enum('provider', ['imap_smtp', 'pop3_smtp', 'gmail', 'microsoft'])->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('mail_accounts')->whereIn('provider', ['pop3_smtp', 'microsoft'])->exists()) {
            throw new RuntimeException('POP3 and Microsoft accounts exist. Remove them, or restore a pre-migration backup, before rolling back provider types.');
        }

        Schema::table('mail_accounts', function (Blueprint $table): void {
            $table->enum('provider', ['gmail', 'imap_smtp'])->change();
        });
    }
};
