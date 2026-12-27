<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * On MySQL and MariaDB the first TIMESTAMP column of a table can be created with ON UPDATE CURRENT_TIMESTAMP,
     * which reset a message's date whenever its flags changed. An explicit default turns that off on any server
     * setting. SQLite, which the desktop app uses, never updates columns by itself.
     */
    public function up(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        Schema::table('mail_messages', function (Blueprint $table): void {
            $table->timestamp('received_at')->useCurrent()->change();
        });
    }

    /** Restoring the automatic update would corrupt message dates again, so there is nothing to undo. */
    public function down(): void {}
};
