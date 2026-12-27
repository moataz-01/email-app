<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Messages the user deleted for good from accounts that download everything on the server (POP3),
     * so the next download does not bring them back. provider_id is byte-sensitive, as in mail_messages.
     */
    public function up(): void
    {
        Schema::create('mail_deleted_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mail_account_id')->constrained()->cascadeOnDelete();
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->binary('provider_id', length: 1020);
            } else {
                $table->string('provider_id');
            }
            $table->timestamps();
            $table->unique(['mail_account_id', 'provider_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_deleted_messages');
    }
};
