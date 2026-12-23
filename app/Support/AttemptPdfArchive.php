<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

final class AttemptPdfArchive
{
    public static function create(Collection $attempts): string
    {
        abort_unless(class_exists(ZipArchive::class), 503, 'Host cần bật PHP extension zip để xuất file ZIP.');
        // Separate PDFs each embed their own fonts, so large ZIP exports need more time.
        if (function_exists('set_time_limit')) {
            set_time_limit(120);
        }
        $directory = storage_path('app/private/result-exports');
        File::ensureDirectoryExists($directory, 0700);
        $archive = tempnam($directory, 'results-');
        if ($archive === false) {
            throw new RuntimeException('Không tạo được file ZIP tạm.');
        }
        $zip = new ZipArchive;
        $sources = [];
        $complete = false;
        register_shutdown_function(function () use (&$complete, &$sources, &$zip, $archive) {
            if (! $complete) {
                $zip = null;
                foreach ([$archive, ...$sources] as $path) {
                    @unlink($path);
                }
            }
        });
        try {
            if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Không mở được file ZIP.');
            }
            // Keep separate attempts for the same person together in one PDF.
            foreach ($attempts->groupBy(fn ($attempt) => $attempt->access->user->id) as $studentAttempts) {
                $student = $studentAttempts->first()->access->user;
                $name = Str::slug($student->name.'-'.$student->email);
                $name = substr($name, 0, 140) ?: 'thi-sinh';
                $source = tempnam($directory, 'student-');
                if ($source === false) {
                    throw new RuntimeException('Không tạo được PDF tạm.');
                }
                $sources[] = $source;
                $pdf = AttemptPdf::renderMany($studentAttempts);
                if (file_put_contents($source, $pdf) !== strlen($pdf)) {
                    throw new RuntimeException('Không ghi được PDF tạm.');
                }
                unset($pdf);
                if (! $zip->addFile($source, $name.'-id'.$student->id.'.pdf')) {
                    throw new RuntimeException('Không thêm được PDF vào ZIP.');
                }
                gc_collect_cycles();
            }
            if (! $zip->close()) {
                throw new RuntimeException('Không hoàn tất được file ZIP.');
            }
            $complete = true;

            return $archive;
        } finally {
            if (! $complete) {
                // Release file handles before removing partial exports on Windows.
                $zip = null;
                File::delete($archive);
            }
            File::delete($sources);
        }
    }
}
