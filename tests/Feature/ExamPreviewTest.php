<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ExamPreviewTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $group = QuestionGroup::create(['exam_track' => 'toeic', 'part' => 3, 'title' => 'Conversation', 'passage' => 'Original transcript', 'media_path' => 'audio/original.mp3', 'created_by' => $admin->id]);
        $exam = Exam::create(['exam_track' => 'toeic', 'title' => 'Preview exam', 'duration_minutes' => 120, 'status' => 'draft', 'created_by' => $admin->id]);
        $questions = collect(range(1, 3))->map(function ($position) use ($admin, $group, $exam) {
            $question = Question::create(['exam_track' => 'toeic', 'part' => 3, 'question_group_id' => $group->id, 'content' => 'Question '.$position, 'kind' => 'mcq', 'options' => ['A' => 'First', 'B' => 'Second', 'C' => 'Third'], 'correct_option' => 'A', 'difficulty' => 'medium', 'created_by' => $admin->id]);
            $exam->questions()->attach($question->id, ['position' => $position]);
            return $question;
        });
        return [$admin, $exam, $questions, $group];
    }

    private function changes(): array
    {
        return ['content' => '<p>Updated <strong>question</strong></p>', 'options' => ['A' => 'One', 'B' => 'Two', 'C' => '', 'D' => ''], 'correct_option' => 'B', 'explanation' => 'Explanation'];
    }

    public function test_exam_information_can_be_edited_after_closing_an_exam_with_granted_access(): void
    {
        [$admin, $exam] = $this->fixture();
        $student = User::factory()->create(['role' => 'student', 'exam_track' => 'toeic']);
        $access = \App\Models\ExamAccess::create([
            'user_id' => $student->id, 'exam_id' => $exam->id, 'exam_date' => now()->toDateString(),
            'access_mode' => 'day', 'max_attempts' => 1, 'created_by' => $admin->id,
        ]);
        $exam->update(['status' => 'published']);
        $url = '/manage/toeic/exams/'.$exam->id;
        $changes = ['title' => 'Updated exam', 'description' => 'New description', 'duration_minutes' => 90];
        $this->actingAs($admin)->put($url, $changes)->assertSessionHasErrors('exam');
        $this->assertSame('Preview exam', $exam->fresh()->title);
        $this->put($url.'/status', ['status' => 'draft'])->assertSessionHasNoErrors();
        $this->put($url, $changes)->assertSessionHasNoErrors();
        $this->assertSame('Updated exam', $exam->fresh()->title);
        $this->assertSame(90, $exam->fresh()->duration_minutes);
        $this->assertModelExists($access);
        $this->assertSame(3, $exam->questions()->count());
    }

    public function test_preview_includes_the_same_order_and_material_as_the_exam(): void
    {
        [$admin, $exam, $questions] = $this->fixture();
        $this->actingAs($admin)->get('/manage/toeic/exams/'.$exam->id.'/preview')->assertInertia(fn (Assert $page) => $page
            ->component('ExamPreview')->has('questions', 3)->where('questions.0.id', $questions[0]->id)
            ->where('questions.0.media_path', 'audio/original.mp3')->where('questions.0.correct_option', 'A'));
    }

    public function test_edit_is_scoped_to_this_draft_and_preserves_question_order(): void
    {
        [$admin, $exam, $questions] = $this->fixture();
        $this->actingAs($admin)->put('/manage/toeic/exams/'.$exam->id.'/questions/'.$questions[1]->id, $this->changes())->assertSessionHasNoErrors();
        $updated = $exam->questions()->get();
        $this->assertSame($questions[0]->id, $updated[0]->id);
        $this->assertSame($questions[2]->id, $updated[2]->id);
        $this->assertNotSame($questions[1]->id, $updated[1]->id);
        $this->assertSame('B', $updated[1]->correct_option);
        $this->assertSame('Question 2', $questions[1]->fresh()->content);
        $this->assertSame('Original transcript', $updated[1]->group->passage);
    }

    public function test_preview_loads_only_one_part_and_fetches_others_on_demand(): void
    {
        [$admin, $exam, $questions] = $this->fixture();
        $reading = $questions[0]->replicate();
        $reading->fill(['part' => 5, 'question_group_id' => null, 'content' => str_repeat('Reading text ', 500)]);
        $reading->save();
        $exam->questions()->attach($reading->id, ['position' => 4]);
        $url = '/manage/toeic/exams/'.$exam->id.'/preview';
        $this->actingAs($admin)->get($url)->assertInertia(fn (Assert $page) => $page
            ->has('question_index', 4)->has('questions', 3)->where('active_part', '3')->missing('questions.0.group')->missing('question_index.0.content'));
        $this->getJson($url.'/part/5')->assertOk()->assertJsonCount(1, 'questions')->assertJsonPath('questions.0.id', $reading->id);
        $this->getJson($url.'/preload')->assertOk()->assertJsonCount(4, 'questions')->assertJsonMissingPath('questions.0.group');
        $this->get($url.'?part=5')->assertInertia(fn (Assert $page) => $page->where('active_part', '5')->has('questions', 1));
        $this->getJson($url.'/part/8')->assertNotFound();
        $this->actingAs(User::factory()->create())->getJson($url.'/part/5')->assertForbidden();
        $this->getJson($url.'/preload')->assertForbidden();
    }

    public function test_image_upload_can_be_previewed_and_saved_without_changing_other_material(): void
    {
        Storage::fake('public');
        [$admin, $exam, $questions, $group] = $this->fixture();
        $this->actingAs($admin)->post('/manage/toeic/exams/'.$exam->id.'/questions/'.$questions[0]->id,
            $this->changes() + ['_method' => 'put', 'media_file' => UploadedFile::fake()->image('replacement.png', 600, 400)])
            ->assertSessionHasNoErrors()->assertRedirect('/manage/toeic/exams/'.$exam->id.'/preview?part=3');
        $updated = $exam->questions()->with('group')->get();
        $path = $updated[0]->group->media_path;
        Storage::disk('public')->assertExists($path);
        $this->assertStringStartsWith('questions/images/', $path);
        $this->assertSame($path, $updated[2]->group->media_path);
        $this->assertSame('audio/original.mp3', $group->fresh()->media_path);
    }

    public function test_standalone_questions_can_gain_an_image_and_invalid_uploads_are_rejected(): void
    {
        Storage::fake('public');
        [$admin, $exam, $questions] = $this->fixture();
        $questions[0]->update(['question_group_id' => null, 'part' => 1]);
        $url = '/manage/toeic/exams/'.$exam->id.'/questions/'.$questions[0]->id;
        $this->actingAs($admin)->post($url, $this->changes() + ['_method' => 'put', 'media_file' => UploadedFile::fake()->create('bad.svg', 1, 'image/svg+xml')])->assertSessionHasErrors('media_file');
        $this->assertCount(0, Storage::disk('public')->allFiles());
        $this->post($url, $this->changes() + ['_method' => 'put', 'media_file' => UploadedFile::fake()->image('new.jpg', 600, 400)])->assertSessionHasNoErrors();
        $updated = $exam->questions()->first();
        $this->assertNotNull($updated->question_group_id);
        Storage::disk('public')->assertExists($updated->group->media_path);
    }

    public function test_changing_material_keeps_the_three_conversation_questions_together(): void
    {
        [$admin, $exam, $questions, $group] = $this->fixture();
        $this->actingAs($admin)->put('/manage/toeic/exams/'.$exam->id.'/questions/'.$questions[0]->id, $this->changes() + ['passage' => 'Updated transcript', 'media_path' => 'audio/new.mp3'])->assertSessionHasNoErrors();
        $updated = $exam->questions()->with('group')->get();
        $this->assertCount(3, $updated);
        $this->assertCount(1, $updated->pluck('question_group_id')->unique());
        $this->assertNotSame($group->id, $updated[0]->question_group_id);
        $this->assertSame('audio/new.mp3', $updated[2]->group->media_path);
        $this->assertSame('audio/original.mp3', $group->fresh()->media_path);
    }

    public function test_preview_and_edit_enforce_role_track_ownership_and_publication_status(): void
    {
        [$admin, $exam, $questions] = $this->fixture();
        $url = '/manage/toeic/exams/'.$exam->id;
        $student = User::factory()->create();
        $this->actingAs($student)->get($url.'/preview')->assertForbidden();
        $teacher = User::factory()->create(['role' => 'teacher', 'managed_tracks' => ['toeic']]);
        $this->actingAs($teacher)->get($url.'/preview')->assertForbidden();
        $this->put($url.'/questions/'.$questions[0]->id, $this->changes())->assertForbidden();
        $this->actingAs($admin)->get('/manage/vstep/exams/'.$exam->id.'/preview')->assertNotFound();
        $exam->update(['status' => 'published']);
        $this->put($url.'/questions/'.$questions[0]->id, $this->changes())->assertStatus(422);
        $exam->update(['status' => 'draft']);
        $this->put($url.'/questions/'.$questions[0]->id, array_replace($this->changes(), ['correct_option' => 'D']))->assertSessionHasErrors('correct_option');
        $this->put($url.'/questions/'.$questions[0]->id, array_replace($this->changes(), ['content' => '<p><br></p>']))->assertSessionHasErrors('content');
    }
}
