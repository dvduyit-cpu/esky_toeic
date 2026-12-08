<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_accesses', function (Blueprint $table) {
            $table->unsignedInteger('quota_start_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('exam_accesses', function (Blueprint $table) {
            $table->dropColumn('quota_start_count');
        });
    }
};
