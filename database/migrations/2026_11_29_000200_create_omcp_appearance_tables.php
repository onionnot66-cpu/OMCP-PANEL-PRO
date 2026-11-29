<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('omcp_appearance', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('revision')->default(1);
            $table->json('theme')->nullable();
            $table->json('previous')->nullable();
        });
        DB::table('omcp_appearance')->insert(['id' => 1]);
        Schema::create('omcp_user_appearance', function (Blueprint $table) {
            $table->unsignedInteger('user_id')->primary();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->json('preferences');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('omcp_user_appearance');
        Schema::dropIfExists('omcp_appearance');
    }
};
