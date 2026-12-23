<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\ExamAccess;
use App\Models\ExamAttempt;
use App\Models\ExamRound;
use App\Models\SoftwareSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AttemptPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_hundred_full_scorecards_render_within_shared_host_limits(): void
    {
        $process = new Process([
            PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'max_execution_time=30',
            base_path('tests/Fixtures/render_toeic_scorecards.php'),
        ], base_path());
        $process->setTimeout(30);
        $process->mustRun();
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(100, $result['pages']);
        $this->assertLessThan(128 * 1024 * 1024, $result['peak_bytes']);
        $this->assertLessThan(30, $result['seconds']);
    }

    private function fixture(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $student = User::factory()->create(['role' => 'student', 'exam_track' => 'toeic', 'name' => 'Nguyễn Văn An']);
        $exam = Exam::create(['title' => 'Đề kiểm tra Reading', 'exam_track' => 'toeic', 'duration_minutes' => 60, 'status' => 'published', 'created_by' => $admin->id]);
        $access = ExamAccess::create(['user_id' => $student->id, 'exam_id' => $exam->id, 'exam_date' => now()->toDateString(), 'access_mode' => 'day', 'max_attempts' => 1, 'created_by' => $admin->id]);
        $attempt = ExamAttempt::create(['exam_access_id' => $access->id, 'attempt_number' => 1,
            'questions_snapshot' => [
                ['id' => 1, 'part' => 5, 'content' => 'Choose <script>alert(1)</script>', 'correct_option' => 'A', 'options' => ['A' => 'First option', 'B' => 'Second option'], 'max_points' => 1],
                ['id' => 2, 'part' => 7, 'kind' => 'essay', 'content' => 'Viết đoạn văn.', 'max_points' => 5],
            ], 'answers' => [1 => 'A', 2 => 'Bài làm tiếng Việt.'], 'manual_scores' => [2 => 4], 'started_at' => now(), 'expires_at' => now()->addHour()]);
        $attempt->finish();

        return [$admin, $student, $attempt];
    }

    public function test_admin_can_preview_and_download_a_real_pdf(): void
    {
        [$admin, , $attempt] = $this->fixture();
        $this->actingAs($admin);
        foreach (['' => 'inline', '?download=1' => 'attachment'] as $query => $disposition) {
            $response = $this->get('/manage/toeic/results/'.$attempt->id.'/pdf'.$query);
            $response->assertOk()->assertHeader('Content-Type', 'application/pdf')
                ->assertHeader('Content-Disposition', $disposition.'; filename="bai-lam-'.$attempt->id.'.pdf"');
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            $this->assertStringContainsString('%%EOF', $response->getContent());
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
    }

    public function test_document_contains_saved_answers_marks_and_escaped_question_content(): void
    {
        [, , $attempt] = $this->fixture();
        $html = view('pdf.attempt', ['attempt' => $attempt, 'branding' => SoftwareSetting::current(), 'images' => [], 'exportedAt' => now()])->render();
        $this->assertStringContainsString('Nguyễn Văn An', $html);
        $this->assertStringContainsString('Bài làm tiếng Việt.', $html);
        $this->assertStringContainsString('First option', $html);
        $this->assertStringContainsString('4 / 5', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function test_export_respects_staff_ownership_tracks_and_candidate_score_privacy(): void
    {
        [$admin, $student, $attempt] = $this->fixture();
        $url = '/manage/toeic/results/'.$attempt->id.'/pdf';
        $this->get($url)->assertRedirect('/admin/login');
        $this->actingAs($student)->get($url)->assertForbidden();
        $teacher = User::factory()->create(['role' => 'teacher', 'managed_tracks' => ['toeic']]);
        $this->actingAs($teacher)->get($url)->assertForbidden();
        $this->actingAs($admin)->get('/manage/vstep/results/'.$attempt->id.'/pdf')->assertNotFound();
        $attempt->update(['submitted_at' => null]);
        $this->get($url)->assertStatus(422);
    }

    public function test_bulk_pdf_filters_rounds_selection_and_permissions(): void
    {
        [$admin, $student, $attempt] = $this->fixture();
        $attempt->update(['questions_snapshot' => [['id' => 1, 'part' => 1, 'correct_option' => 'A']], 'answers' => [1 => 'A']]);
        $round = ExamRound::create(['name' => 'Khóa A', 'exam_track' => 'toeic', 'exam_id' => $attempt->access->exam_id, 'exam_date' => now()->toDateString(), 'created_by' => $admin->id]);
        $attempt->access->update(['exam_round_id' => $round->id]);
        $second = $attempt->replicate();
        $second->attempt_number = 2;
        $second->save();
        $pending = $attempt->replicate();
        $pending->attempt_number = 3;
        $pending->submitted_at = null;
        $pending->save();
        $url = '/manage/toeic/results/export-pdf';
        $this->actingAs($admin);
        foreach (['?exam_round_id='.$round->id => 2, '?ids[]='.$second->id => 1] as $query => $expected) {
            $response = $this->get($url.$query)->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
            preg_match_all('~/Type\s*/Page\b~', $response->getContent(), $pages);
            $this->assertCount($expected, $pages[0]);
        }
        $this->get($url.'?ids[]='.$pending->id)->assertStatus(422);
        $this->get($url.'?search=Nobody')->assertStatus(422);
        $this->getJson($url.'?ids=bad')->assertUnprocessable();
        $this->actingAs($student)->get($url)->assertForbidden();
        $teacher = User::factory()->create(['role' => 'teacher', 'managed_tracks' => ['toeic']]);
        $this->actingAs($teacher)->get($url.'?ids[]='.$attempt->id)->assertStatus(422);
        $this->actingAs($admin)->get('/manage/vstep/results/export-pdf?ids[]='.$attempt->id)->assertStatus(422);
    }

    public function test_results_search_and_page_sizes(): void
    {
        [$admin, $student, $attempt] = $this->fixture();
        for ($number = 2; $number <= 21; $number++) {
            $copy = $attempt->replicate();
            $copy->attempt_number = $number;
            $copy->save();
        }
        $this->actingAs($admin);
        foreach ([10, 20, 50, 100] as $size) {
            $this->get('/manage/toeic/results?per_page='.$size.'&search='.urlencode($student->email))->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Results')->where('results.per_page', $size)->where('results.total', 21)->has('results.data', min(21, $size)));
        }
        $this->get('/manage/toeic/results?search='.urlencode('Nguyễn Văn An'))->assertInertia(fn (AssertableInertia $page) => $page->where('results.total', 21));
        $this->get('/manage/toeic/results?search=Nobody')->assertInertia(fn (AssertableInertia $page) => $page->where('results.total', 0));
        $this->getJson('/manage/toeic/results?per_page=999')->assertUnprocessable();
    }

    public function test_multiple_round_filters_apply_to_results_excel_and_pdf(): void
    {
        [$admin, , $attempt] = $this->fixture();
        $rounds = [];
        foreach (range(1, 3) as $number) {
            $round = ExamRound::create(['name' => 'Khóa '.$number, 'exam_track' => 'toeic', 'exam_id' => $attempt->access->exam_id, 'exam_date' => now()->toDateString(), 'created_by' => $admin->id]);
            $student = User::factory()->create(['role' => 'student', 'exam_track' => 'toeic']);
            $access = $attempt->access->replicate();
            $access->user_id = $student->id;
            $access->exam_round_id = $round->id;
            $access->save();
            $copy = $attempt->replicate();
            $copy->exam_access_id = $access->id;
            $copy->questions_snapshot = [['id' => 1, 'part' => 1, 'correct_option' => 'A']];
            $copy->answers = [1 => 'A'];
            $copy->save();
            $rounds[] = $round;
        }
        $query = http_build_query(['exam_round_ids' => [$rounds[0]->id, $rounds[1]->id], 'per_page' => 10]);
        $this->actingAs($admin)->get('/manage/toeic/results?'.$query)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('results.total', 2)->where('results.per_page', 10)->has('filters.exam_round_ids', 2));
        $this->get('/manage/toeic/results?exam_round_id='.$rounds[0]->id)->assertInertia(fn (AssertableInertia $page) => $page->where('results.total', 1));
        $response = $this->get('/manage/toeic/results/export-pdf?'.$query)->assertOk();
        preg_match_all('~/Type\s*/Page\b~', $response->getContent(), $pages);
        $this->assertCount(2, $pages[0]);
        $excel = $this->get('/manage/toeic/results/export?'.$query)->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'round-filter-');
        file_put_contents($path, $excel->streamedContent());
        try {
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            $this->assertSame(3, $sheet->getHighestDataRow());
            $names = [$sheet->getCell('D2')->getValue(), $sheet->getCell('D3')->getValue()];
            sort($names);
            $this->assertSame(['Khóa 1', 'Khóa 2'], $names);
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
        $this->getJson('/manage/toeic/results?exam_round_ids=bad')->assertUnprocessable();
        $this->getJson('/manage/toeic/results?exam_round_ids[]=999999')->assertUnprocessable();
        $otherExam = Exam::create(['title' => 'VSTEP', 'exam_track' => 'vstep', 'duration_minutes' => 60, 'created_by' => $admin->id]);
        $otherRound = ExamRound::create(['name' => 'VSTEP', 'exam_track' => 'vstep', 'exam_id' => $otherExam->id, 'exam_date' => now()->toDateString(), 'created_by' => $admin->id]);
        $this->getJson('/manage/toeic/results?exam_round_ids[]='.$otherRound->id)->assertUnprocessable();
    }

    public function test_zip_export_contains_one_pdf_per_person_and_honors_selection(): void
    {
        [$admin, , $attempt] = $this->fixture();
        $attempt->update(['questions_snapshot' => [['id' => 1, 'part' => 1, 'correct_option' => 'A']], 'answers' => [1 => 'A']]);
        $second = $attempt->replicate();
        $second->attempt_number = 2;
        $second->save();
        $otherStudent = User::factory()->create(['role' => 'student', 'exam_track' => 'toeic', 'name' => '../Nguyễn Văn An', 'email' => 'TS002']);
        $otherAccess = $attempt->access->replicate();
        $otherAccess->user_id = $otherStudent->id;
        $otherAccess->save();
        $otherAttempt = $attempt->replicate();
        $otherAttempt->exam_access_id = $otherAccess->id;
        $otherAttempt->save();
        $this->actingAs($admin);
        $url = '/manage/toeic/results/export-pdf?format=zip';
        foreach (['' => [2, 1], '&ids[]='.$otherAttempt->id => [1]] as $selection => $expectedPages) {
            $response = $this->get($url.$selection)->assertOk()->assertHeader('Content-Type', 'application/zip');
            $this->assertStringContainsString('.zip', $response->headers->get('Content-Disposition'));
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $path = $response->baseResponse->getFile()->getPathname();
            $zip = new \ZipArchive;
            try {
                $this->assertTrue($zip->open($path));
                $this->assertSame(count($expectedPages), $zip->numFiles);
                $actualPages = [];
                foreach (range(0, $zip->numFiles - 1) as $index) {
                    $name = $zip->getNameIndex($index);
                    $this->assertMatchesRegularExpression('/^[a-z0-9-]+-id\d+\.pdf$/', $name);
                    $pdf = $zip->getFromIndex($index);
                    $this->assertStringStartsWith('%PDF-', $pdf);
                    preg_match_all('~/Type\s*/Page\b~', $pdf, $pages);
                    $actualPages[] = count($pages[0]);
                }
                sort($actualPages);
                sort($expectedPages);
                $this->assertSame($expectedPages, $actualPages);
            } finally {
                $zip->close();
                @unlink($path);
            }
        }
        $this->assertSame([], glob(storage_path('app/private/result-exports/student-*')));
        $this->getJson('/manage/toeic/results/export-pdf?format=exe')->assertUnprocessable();
        $teacher = User::factory()->create(['role' => 'teacher', 'managed_tracks' => ['toeic']]);
        $this->actingAs($teacher)->get($url.'&ids[]='.$attempt->id)->assertStatus(422);
    }

    public function test_full_toeic_scorecard_has_all_answers_parts_and_exactly_one_a4_page(): void
    {
        [$admin, , $attempt] = $this->fixture();
        $questions = [];
        $answers = [];
        for ($number = 1; $number <= 200; $number++) {
            $part = match (true) {
                $number <= 6 => 1, $number <= 31 => 2, $number <= 70 => 3,
                $number <= 100 => 4, $number <= 130 => 5, $number <= 146 => 6,
                default => 7,
            };
            $questions[] = ['id' => $number, 'part' => $part, 'correct_option' => 'A', 'content' => 'Question '.$number];
            if ($number % 3 !== 0) {
                $answers[$number] = $number % 3 === 1 ? 'A' : 'B';
            }
        }
        $attempt->update(['questions_snapshot' => $questions, 'answers' => $answers]);
        $attempt->calculateScore();
        $html = view('pdf.scorecard', ['attempt' => $attempt, 'branding' => SoftwareSetting::current(), 'exportedAt' => now()])->render();
        $this->assertSame(200, substr_count($html, 'data-question='));
        $this->assertSame(134, $attempt->answer_statistics['answered']);
        $this->assertSame(66, $attempt->answer_statistics['unanswered']);
        $this->assertStringContainsString('Đã làm: <strong>134</strong>', $html);
        $this->assertStringContainsString('Chưa làm: <strong>66</strong>', $html);
        $this->assertStringContainsString('Đã làm: 4 · Chưa làm: 2', $html);
        foreach (range(1, 7) as $part) {
            $this->assertStringContainsString('Part '.$part, $html);
        }
        $this->assertStringContainsString('class="correct">A</td><td class="key">A</td>', $html);
        $this->assertStringContainsString('class="incorrect">B</td><td class="key">A</td>', $html);
        $this->assertStringContainsString('class="incorrect">—</td><td class="key">A</td>', $html);
        $response = $this->actingAs($admin)->get('/manage/toeic/results/'.$attempt->id.'/pdf');
        $response->assertOk();
        $pdf = $response->getContent();
        preg_match_all('~/Type\s*/Page\b~', $pdf, $pages);
        $this->assertCount(1, $pages[0]);
        $this->assertMatchesRegularExpression('~/MediaBox\s*\[0[.0]*\s+0[.0]*\s+595\.\d+\s+841\.\d+\]~', $pdf);
        $second = $attempt->replicate();
        $second->attempt_number = 2;
        $second->save();
        $bulk = $this->get('/manage/toeic/results/export-pdf?ids[]='.$attempt->id.'&ids[]='.$second->id)->assertOk();
        preg_match_all('~/Type\s*/Page\b~', $bulk->getContent(), $bulkPages);
        $this->assertCount(2, $bulkPages[0]);
    }
}
