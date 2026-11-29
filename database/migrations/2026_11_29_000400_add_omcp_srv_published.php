<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('omcp_game_routes', function (Blueprint $table) {
            $table->boolean('srv_published')->default(false);
        });
    }
    public function down(): void
    {
        Schema::table('omcp_game_routes', fn (Blueprint $table) => $table->dropColumn('srv_published'));
    }
};
