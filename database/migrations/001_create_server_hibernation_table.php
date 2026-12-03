<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_hibernation', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('server_id')->unique();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            // 0 = never hibernate this server
            $table->unsignedInteger('idle_minutes')->default(0);
            // when the server was last seen running with nobody on it (null = not empty, or not running)
            $table->timestamp('empty_since')->nullable();
            $table->timestamp('last_hibernated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_hibernation');
    }
};
