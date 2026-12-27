<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * POP3 accounts keep their incoming server apart from the IMAP columns. The password lives in CredentialStore.
     */
    public function up(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table): void {
            $table->string('pop3_host')->nullable();
            $table->unsignedSmallInteger('pop3_port')->nullable();
            $table->enum('pop3_encryption', ['tls', 'starttls'])->nullable();
            $table->string('pop3_username')->nullable();
            $table->string('pop3_status')->nullable();
            $table->unsignedSmallInteger('pop3_delete_after_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table): void {
            $table->dropColumn(['pop3_host', 'pop3_port', 'pop3_encryption', 'pop3_username', 'pop3_status', 'pop3_delete_after_days']);
        });
    }
};
