<?php

namespace Tests\Feature;

use App\Support\ExamMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExamMediaTest extends TestCase
{
    public function test_display_uses_an_available_optimized_image_and_keeps_audio_and_original_paths_intact(): void
    {
        Storage::fake('public');
        $path = 'exam-media/photo.png';
        $this->assertSame($path, ExamMedia::displayPath($path));
        $optimized = ExamMedia::optimizedPath($path);
        Storage::disk('public')->put($optimized, 'optimized image');
        $this->assertSame($optimized, ExamMedia::displayPath($path));
        $this->assertSame('audio/listening.mp3', ExamMedia::displayPath('audio/listening.mp3'));
        $this->assertNull(ExamMedia::displayPath(null));
        $this->assertFalse(ExamMedia::optimize('../outside.png'));
    }

    public function test_optimization_never_replaces_the_original_file(): void
    {
        Storage::fake('public');
        $path = UploadedFile::fake()->image('test.png', 600, 800)->store('questions/images', 'public');
        $original = Storage::disk('public')->get($path);
        ExamMedia::optimize($path);
        $this->assertSame($original, Storage::disk('public')->get($path));
        $optimized = ExamMedia::optimizedPath($path);
        if (Storage::disk('public')->exists($optimized)) {
            $this->assertLessThan(strlen($original), Storage::disk('public')->size($optimized));
        }
    }
}
