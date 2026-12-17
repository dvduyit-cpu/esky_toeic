<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ToeicQuestionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ToeicQuestionSeederTest extends TestCase
{
    use RefreshDatabase;

    private function media(): void
    {
        Storage::fake('public');
        foreach ([1, 2] as $number) {
            $data = json_decode(file_get_contents(database_path('seeders/data/toeic-ets-2026-test-'.$number.'.json')), true);
            foreach ($data['groups'] as $group) {
                if ($group['media_path']) Storage::disk('public')->put($group['media_path'], 'image fixture');
            }
        }
    }

    public function test_default_seed_imports_the_full_exam_and_reruns_without_overwriting_content_or_password(): void
    {
        $this->media();
        $admin = User::factory()->create(['role' => 'admin']);
        $password = $admin->getRawOriginal('password');
        $this->seed(DatabaseSeeder::class);
        $exam = Exam::firstOrFail();
        $this->assertSame('ETS TOEIC 2026 - Test 1', $exam->title);
        $this->assertSame('draft', $exam->status);
        $this->assertSame(200, $exam->questions()->count());
        $this->assertSame([1 => 6, 2 => 25, 3 => 39, 4 => 30, 5 => 30, 6 => 16, 7 => 54], $exam->questions()->get()->countBy('part')->sortKeys()->all());
        $this->assertSame(range(1, 200), $exam->questions()->get()->pluck('pivot.position')->all());
        $exam->questions()->first()->update(['content' => 'Edited on hosting']);
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(2, Exam::count());
        $this->assertSame(400, Question::count());
        $this->assertSame(96, QuestionGroup::count());
        $second = Exam::where('title', 'ETS TOEIC 2026 - Đề 2')->firstOrFail();
        $this->assertSame('draft', $second->status);
        $this->assertSame(range(1, 200), $second->questions()->get()->pluck('pivot.position')->all());
        $this->assertSame('B', $second->questions()->first()->correct_option);
        $this->assertSame('Edited on hosting', $exam->questions()->first()->content);
        $this->assertSame($password, $admin->fresh()->getRawOriginal('password'));
    }

    public function test_missing_media_aborts_without_creating_a_partial_bank(): void
    {
        Storage::fake('public');
        User::factory()->create(['role' => 'admin']);
        try {
            $this->seed(ToeicQuestionSeeder::class);
            $this->fail('Missing images must abort the import.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('storage/app/public/', $exception->getMessage());
        }
        $this->assertSame(0, Exam::count());
        $this->assertSame(0, Question::count());
        $this->assertSame(0, QuestionGroup::count());
    }

    public function test_existing_incomplete_exam_is_preserved_for_review(): void
    {
        $this->media();
        $admin = User::factory()->create(['role' => 'admin']);
        Exam::create(['title' => 'ETS TOEIC 2026 - Test 1', 'exam_track' => 'toeic', 'duration_minutes' => 120, 'status' => 'draft', 'created_by' => $admin->id]);
        try {
            $this->seed(ToeicQuestionSeeder::class);
            $this->fail('Existing incomplete exams must not be replaced.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('200', $exception->getMessage());
        }
        $this->assertSame(1, Exam::count());
        $this->assertSame(0, Question::count());
    }
}
