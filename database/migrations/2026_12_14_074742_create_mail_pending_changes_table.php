<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Changes made in Letter that still have to reach an IMAP server. Each row names the message by the
     * folder, UIDVALIDITY and UID it had when the user acted, so it stays valid after the local copy moves.
     */
    public function up(): void
    {
        Schema::create('mail_pending_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mail_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mailbox_id');
            $table->string('uid', 20);
            $table->string('uid_validity', 20);
            $table->string('action', 20);
            $table->foreignId('target_mailbox_id')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamps();
            $table->foreign(['mailbox_id', 'mail_account_id'])->references(['id', 'mail_account_id'])->on('mailboxes')->cascadeOnDelete();
            $table->foreign(['target_mailbox_id', 'mail_account_id'])->references(['id', 'mail_account_id'])->on('mailboxes')->cascadeOnDelete();
            $table->index(['mail_account_id', 'id']);
            $table->index(['mailbox_id', 'uid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_pending_changes');
    }
};
