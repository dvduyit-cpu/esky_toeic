<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_attempts', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable()->change();
            $table->unsignedSmallInteger('duration_minutes')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('exam_attempts')->whereNull('started_at')->update(['started_at' => DB::raw('created_at')]);
        Schema::table('exam_attempts', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable(false)->change();
            $table->dropColumn('duration_minutes');
        });
    }
};
