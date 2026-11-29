<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('omcp_uploads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedInteger('actor_id');
            $table->unsignedInteger('node_id');
            $table->uuid('instance_id');
            $table->string('world', 48);
            $table->unsignedInteger('bytes');
            $table->unsignedInteger('received')->default(0);
            $table->json('hashes');
            $table->char('manifest_hash', 64);
            $table->uuid('job_id')->nullable();
            $table->timestamp('expires_at')->index();
            $table->index(['actor_id','instance_id','manifest_hash']);
        });
    }

    public function down(): void { Schema::dropIfExists('omcp_uploads'); }
};
