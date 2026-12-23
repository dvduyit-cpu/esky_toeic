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
            // NULL separates derived results from the unique sequence of actual exam attempts.
            $table->unsignedSmallInteger('attempt_number')->nullable()->change();
            $table->json('merge_sources')->nullable();
            $table->foreignId('merged_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('exam_attempts')->whereNotNull('merge_sources')->exists()) {
            throw new RuntimeException('Cần xử lý kết quả ghép trước khi rollback để tránh mất dữ liệu.');
        }
        Schema::table('exam_attempts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('merged_by');
            $table->dropColumn('merge_sources');
            $table->unsignedSmallInteger('attempt_number')->nullable(false)->change();
        });
    }
};
