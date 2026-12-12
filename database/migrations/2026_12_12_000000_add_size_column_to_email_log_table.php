<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class AddSizeColumnToEmailLogTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // Each email's size in bytes, for the automatic cleanup's size limit (EMAIL_LOG_MAX_SIZE_MB).
        // The cleanup works the sizes out itself, also for the emails already in the log, so this
        // migration only adds the column and stays quick.
        Schema::table('email_log', function (Blueprint $table) {
            $table->unsignedBigInteger('size')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('email_log', function (Blueprint $table) {
            $table->dropColumn('size');
        });
    }
}
