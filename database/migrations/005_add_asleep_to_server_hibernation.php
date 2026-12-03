<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Set only when the plugin itself stopped the server for being idle; any start, restart, stop or kill clears it.
    // Wakers only answer (and wake) servers that are asleep, so a server stopped by hand stays off.
    public function up(): void
    {
        Schema::table('server_hibernation', function (Blueprint $table) {
            $table->boolean('asleep')->default(false)->after('idle_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('server_hibernation', function (Blueprint $table) {
            $table->dropColumn('asleep');
        });
    }
};
