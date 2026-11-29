<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('omcp_sftp_access', function (Blueprint $table) {
            $table->uuid('instance_id')->primary();
            $table->unsignedInteger('owner_id');
            $table->string('host', 253);
            $table->unsignedSmallInteger('port');
            $table->string('username', 32);
            $table->string('fingerprint', 64);
            $table->timestamps();
            $table->foreign('instance_id')->references('id')->on('omcp_instances')->restrictOnDelete();
            $table->unique(['host', 'port', 'username']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('omcp_sftp_access');
    }
};
