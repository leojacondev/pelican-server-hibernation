<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // The message now covers every reason a player cannot join (bans, IP bans, whitelist), not only the whitelist.
    public function up(): void
    {
        if (!DB::table('hibernation_settings')->where('key', 'kick_not_allowed')->exists()) {
            DB::table('hibernation_settings')->where('key', 'kick_not_whitelisted')->update(['key' => 'kick_not_allowed']);
        }
        DB::table('hibernation_settings')->where('key', 'kick_not_whitelisted')->delete();
    }

    public function down(): void
    {
        DB::table('hibernation_settings')->where('key', 'kick_not_allowed')->update(['key' => 'kick_not_whitelisted']);
    }
};
