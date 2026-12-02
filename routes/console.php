<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('exam:optimize-media {--force : Rebuild existing display images}', function () {
    $disk = \Illuminate\Support\Facades\Storage::disk('public');
    $files = array_merge($disk->allFiles('exam-media'), $disk->allFiles('questions/images'));
    $optimized = 0;
    foreach ($files as $file) {
        if (\App\Support\ExamMedia::optimize($file, (bool) $this->option('force'))) $optimized++;
    }
    $this->info('Optimized '.$optimized.' images. Original files preserved.');
})->purpose('Create lighter WebP images for exam display without changing originals');
