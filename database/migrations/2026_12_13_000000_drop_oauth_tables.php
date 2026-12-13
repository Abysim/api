<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

// Passport was removed: the claude.ai OAuth moved to the MCP gateway on bot.abysim.com.
return new class extends Migration
{
    public function up(): void
    {
        foreach (['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_clients'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function down(): void
    {
    }
};
