<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('omcp_marketplace_lock', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
        });
        DB::table('omcp_marketplace_lock')->insert(['id'=>1]);
        Schema::create('omcp_packages', function (Blueprint $table) {
            $table->string('package', 90)->primary();
            $table->string('kind', 16);
            $table->string('active', 24)->nullable();
            $table->string('previous', 24)->nullable();
        });
        Schema::create('omcp_package_versions', function (Blueprint $table) {
            $table->string('package', 90);
            $table->string('version', 24);
            $table->string('fingerprint', 64);
            $table->string('digest', 64);
            $table->json('manifest');
            $table->json('payload');
            $table->primary(['package','version']);
            $table->foreign('package')->references('package')->on('omcp_packages')->cascadeOnDelete();
        });
        Schema::create('omcp_package_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('actor_id');
            $table->string('package',90);
            $table->string('version',24)->nullable();
            $table->string('operation',16);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        foreach (['omcp_package_events','omcp_package_versions','omcp_packages','omcp_marketplace_lock'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
