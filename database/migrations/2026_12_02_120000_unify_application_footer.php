<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $row = DB::table('software_settings')->where('id', 1)->first();
        if (! $row) return;
        $data = json_decode($row->data, true, flags: JSON_THROW_ON_ERROR);
        $data['footer_text'] = '© 2026 E-sky center exam v1.0.0 | Phát triển bởi Đặng Việt Duy';
        $data['footer_note'] = '';
        if (strcasecmp(trim($data['software_name'] ?? 'E-SKY EXAM'), 'E-SKY EXAM') === 0) {
            $data['software_name'] = 'E-SKY EXAM';
        }
        DB::table('software_settings')->where('id', 1)->update(['data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Preserve the current branding when rolling back schema changes.
    }
};
