<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\ExamAccess;
use App\Models\ExamAttempt;
use App\Models\Question;
use App\Models\User;
use App\Support\AttemptMerger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ResultMergeTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $this->travelTo(now()->setTime(3, 0));
        $admin = User::factory()->create(['role' => 'admin']);
        $student = User::factory()->create(['role' => 'student', 'exam_track' => 'toeic']);
        $exam = Exam::create(['title' => 'TOEIC ghép Part', 'exam_track' => 'toeic', 'duration_minutes' => 120, 'status' => 'published', 'created_by' => $admin->id]);
        $access = ExamAccess::create(['user_id' => $student->id, 'exam_id' => $exam->id, 'exam_date' => now('Asia/Bangkok')->toDateString(), 'access_mode' => 'day', 'max_attempts' => 3, 'created_by' => $admin->id]);
        $attempts = [];
        foreach ([1, 2] as $number) {
            $questions = [];
            $answers = [];
            $id = 1;
            foreach (AttemptMerger::PART_SIZES as $part => $count) {
                foreach (range(1, $count) as $position) {
                    $correct = $number === 2 && $part >= 6 ? 'B' : 'A';
                    $questions[] = ['id' => $id, 'part' => $part, 'kind' => 'mcq', 'correct_option' => $correct, 'content' => 'Lượt '.$number.' Part '.$part.' câu '.$position, 'max_points' => 1];
                    if (($number === 1 && $part <= 5) || ($number === 2 && $part >= 6)) {
                        $answers[$id] = $correct;
                    }
                    $id++;
                }
            }
            $attempt = ExamAttempt::create(['exam_access_id' => $access->id, 'attempt_number' => $number, 'questions_snapshot' => $questions, 'answers' => $answers, 'started_at' => now()->subHours(2), 'expires_at' => now()]);
            $attempt->finish();
            $attempts[] = $attempt;
        }

        return [$admin, $student, $access, ...$attempts];
    }

    private function payload(ExamAttempt $first, ExamAttempt $second): array
    {
        return ['ids' => [$first->id, $second->id], 'parts' => array_fill_keys(range(1, 5), $first->id) + [6 => $second->id, 7 => $second->id]];
    }

    public function test_merge_copies_selected_parts_recalculates_scores_and_keeps_originals(): void
    {
        [$admin, , $access, $first, $second] = $this->fixture();
        $originals = [$first->fresh()->getAttributes(), $second->fresh()->getAttributes()];
        $this->actingAs($admin)->post('/manage/toeic/results/merge', $this->payload($first, $second))->assertRedirect()->assertSessionHasNoErrors();
        $merged = ExamAttempt::whereNotNull('merge_sources')->firstOrFail();
        $this->assertNull($merged->attempt_number);
        $this->assertSame($admin->id, $merged->merged_by);
        $this->assertSame(200, $merged->correct_count);
        $this->assertSame(200.0, $merged->total_points);
        $this->assertSame(495, $merged->listening_result['scaled']);
        $this->assertSame(495, $merged->reading_result['scaled']);
        $this->assertSame(990, $merged->toeic_total_score);
        $this->assertSame(200, $merged->answer_statistics['answered']);
        $this->assertCount(200, array_unique(array_column($merged->questions_snapshot, 'id')));
        $this->assertSame('B', $merged->questions_snapshot[130]['correct_option']);
        $this->assertSame($second->id, $merged->questions_snapshot[130]['source_attempt_id']);
        $this->assertSame($first->id, $merged->merge_sources[5]['attempt_id']);
        $this->assertSame($second->id, $merged->merge_sources[6]['attempt_id']);
        $this->assertSame($originals, [$first->fresh()->getAttributes(), $second->fresh()->getAttributes()]);
        $this->assertSame(2, $access->fresh()->used_attempts);
        $this->assertSame(1, $access->fresh()->remaining_attempts);
        $this->get('/manage/toeic/results')->assertInertia(fn (Assert $page) => $page->where('results.total', 3));
        $first->update(['answers' => []]);
        $this->assertSame(200, $merged->fresh()->correct_count);
        $this->assertSame(200, $merged->fresh()->answer_statistics['answered']);
    }

    public function test_merge_does_not_consume_or_renumber_real_exam_attempts(): void
    {
        [$admin, $student, $access, $first, $second] = $this->fixture();
        $this->actingAs($admin)->post('/manage/toeic/results/merge', $this->payload($first, $second))->assertSessionHasNoErrors();
        // Multiple derived results can coexist without taking a real attempt number.
        $this->post('/manage/toeic/results/merge', $this->payload($first, $second))->assertSessionHasNoErrors();
        $merged = ExamAttempt::whereNotNull('merge_sources')->firstOrFail();
        $question = Question::create(['part' => 1, 'content' => 'Question', 'options' => ['A' => 'One', 'B' => 'Two'], 'correct_option' => 'A', 'exam_track' => 'toeic', 'created_by' => $admin->id]);
        $access->exam->questions()->attach($question->id, ['position' => 1]);
        $this->actingAs($student)->get('/exam/toeic')->assertInertia(fn (Assert $page) => $page->has('attempts', 2));
        $this->get('/exam/toeic/attempts/'.$merged->id)->assertNotFound();
        $this->post('/exam/toeic/accesses/'.$access->id.'/start')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(3, $access->attempts()->count());
        $this->assertSame(3, $access->attempts()->latest('id')->first()->attempt_number);
        $this->assertSame(0, $access->fresh()->remaining_attempts);
    }

    public function test_selected_sources_are_used_even_when_a_part_has_blank_answers(): void
    {
        [$admin, , , $first, $second] = $this->fixture();
        $data = $this->payload($first, $second);
        $data['parts'][5] = $second->id;
        $this->actingAs($admin)->post('/manage/toeic/results/merge', $data)->assertSessionHasNoErrors();
        $merged = ExamAttempt::whereNotNull('merge_sources')->firstOrFail();
        $this->assertSame(170, $merged->correct_count);
        $this->assertSame(170, $merged->answer_statistics['answered']);
        $this->assertSame(30, $merged->answer_statistics['unanswered']);
        $this->assertSame(0, $merged->answer_statistics['parts'][5]['answered']);
        $this->assertSame(70, $merged->reading_result['correct']);
        $this->assertSame($second->id, $merged->merge_sources[5]['attempt_id']);
    }

    public function test_merge_rejects_invalid_sources_parts_and_unauthorized_staff(): void
    {
        [$admin, $student, $access, $first, $second] = $this->fixture();
        $url = '/manage/toeic/results/merge';
        $data = $this->payload($first, $second);
        $this->actingAs($student)->postJson($url, $data)->assertForbidden();
        $teacher = User::factory()->create(['role' => 'teacher', 'managed_tracks' => ['toeic']]);
        $this->actingAs($teacher)->postJson($url, $data)->assertUnprocessable();
        $this->actingAs($admin)->postJson('/manage/vstep/results/merge', $data)->assertNotFound();
        $bad = $data;
        unset($bad['parts'][7]);
        $this->postJson($url, $bad)->assertUnprocessable();
        $bad = $data;
        $bad['parts'][7] = 999999;
        $this->postJson($url, $bad)->assertUnprocessable();
        $bad = $data;
        $bad['parts'] = array_fill_keys(range(1, 7), $first->id);
        $this->postJson($url, $bad)->assertUnprocessable();
        $second->update(['submitted_at' => null]);
        $this->postJson($url, $data)->assertUnprocessable();
        $second->update(['submitted_at' => now()]);
        $other = User::factory()->create(['role' => 'student', 'exam_track' => 'toeic']);
        $otherAccess = $access->replicate();
        $otherAccess->user_id = $other->id;
        $otherAccess->save();
        $second->update(['exam_access_id' => $otherAccess->id]);
        $this->postJson($url, $data)->assertUnprocessable();
        $second->update(['exam_access_id' => $access->id, 'questions_snapshot' => array_slice($second->questions_snapshot, 0, 199)]);
        $this->postJson($url, $data)->assertUnprocessable();
        $this->assertSame(0, ExamAttempt::whereNotNull('merge_sources')->count());
    }

    public function test_merged_result_exports_to_pdf_and_excel_with_provenance(): void
    {
        [$admin, , , $first, $second] = $this->fixture();
        $this->actingAs($admin)->post('/manage/toeic/results/merge', $this->payload($first, $second))->assertSessionHasNoErrors();
        $merged = ExamAttempt::whereNotNull('merge_sources')->firstOrFail();
        $response = $this->get('/manage/toeic/results/'.$merged->id.'/pdf')->assertOk();
        preg_match_all('~/Type\s*/Page\b~', $response->getContent(), $pages);
        $this->assertCount(1, $pages[0]);
        $response = $this->get('/manage/toeic/results/export')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'merge-xlsx-');
        file_put_contents($path, $response->streamedContent());
        try {
            $book = IOFactory::load($path);
            $rows = $book->getActiveSheet()->toArray();
            $mergedRows = array_values(array_filter(array_slice($rows, 1), fn ($row) => $row[5] === 'Ghép'));
            $this->assertCount(1, $mergedRows);
            $this->assertEquals(990, $mergedRows[0][15]);
            $this->assertSame('Kết quả ghép', $mergedRows[0][32]);
            $this->assertStringContainsString('Part 6: lượt 2 (#'.$second->id.')', $mergedRows[0][33]);
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }
}
