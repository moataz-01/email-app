<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_message_bodies', function (Blueprint $table): void {
            $table->longText('raw')->nullable();
            $table->json('references')->nullable();
            $table->text('notice')->nullable();
        });
        Schema::table('mail_attachments', function (Blueprint $table): void {
            $table->longText('content')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mail_attachments', function (Blueprint $table): void {
            $table->dropColumn('content');
        });
        Schema::table('mail_message_bodies', function (Blueprint $table): void {
            $table->dropColumn(['raw', 'references', 'notice']);
        });
    }
};
