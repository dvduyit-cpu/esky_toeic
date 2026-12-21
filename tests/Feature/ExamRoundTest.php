<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\ExamAccess;
use App\Models\ExamRound;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ExamRoundTest extends TestCase
{
    use RefreshDatabase;

    public function test_rounds_can_be_edited_and_deleted_with_track_and_assignment_protection(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $exam = $this->exam();
        $payload = ['name' => 'Original', 'exam_id' => $exam->id, 'exam_date' => now('Asia/Bangkok')->addDay()->toDateString(), 'access_mode' => 'day', 'max_attempts' => 1];
        $this->post('/manage/toeic/exam-rounds', $payload)->assertSessionHasNoErrors();
        $round = ExamRound::firstOrFail();
        $url = '/manage/toeic/exam-rounds/'.$round->id;
        $this->put($url, array_replace($payload, ['name' => 'Updated', 'max_attempts' => 2]))->assertSessionHasNoErrors();
        $this->assertSame('Updated', $round->fresh()->name);
        $this->delete('/manage/vstep/exam-rounds/'.$round->id)->assertNotFound();
        $student = User::factory()->create(['role' => 'student']);
        $access = ExamAccess::create(['user_id' => $student->id, 'exam_id' => $exam->id, 'exam_round_id' => $round->id, 'exam_date' => $payload['exam_date'], 'access_mode' => 'day', 'max_attempts' => 2, 'created_by' => auth()->id()]);
        $this->put($url, ['name' => 'Renamed'])->assertSessionHasNoErrors();
        $replacement = $this->exam();
        $schedule = array_replace($payload, ['name' => 'Rescheduled', 'exam_id' => $replacement->id, 'exam_date' => now('Asia/Bangkok')->addDays(2)->toDateString(), 'access_mode' => 'session', 'session_name' => 'Afternoon', 'start_time' => '14:00', 'end_time' => '16:00', 'max_attempts' => 3]);
        $this->put($url, $schedule)->assertSessionHasNoErrors();
        foreach ([$round->fresh(), $access->fresh()] as $record) {
            $this->assertEquals($replacement->id, $record->exam_id);
            $this->assertSame($schedule['exam_date'], $record->exam_date->toDateString());
            $this->assertSame('session', $record->access_mode);
            $this->assertSame('Afternoon', $record->session_name);
            $this->assertSame('14:00', substr($record->start_time, 0, 5));
            $this->assertSame('16:00', substr($record->end_time, 0, 5));
            $this->assertEquals(3, $record->max_attempts);
        }
        $this->put($url, array_replace($schedule, ['access_mode' => 'day']))->assertSessionHasNoErrors();
        $this->assertNull($access->fresh()->start_time);
        $this->assertNull($access->fresh()->session_name);
        $this->delete($url)->assertSessionHasErrors('delete');
        $this->assertModelExists($access);
        $access->delete();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertModelMissing($round);
        $this->assertModelExists($exam);
    }

    public function test_assigned_round_edits_validate_and_update_all_accounts_atomically(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $exam = $this->exam();
        $payload = ['name' => 'Original', 'exam_id' => $exam->id, 'exam_date' => now('Asia/Bangkok')->addDay()->toDateString(), 'access_mode' => 'day', 'max_attempts' => 3];
        $this->post('/manage/toeic/exam-rounds', $payload)->assertSessionHasNoErrors();
        $round = ExamRound::firstOrFail();
        $url = '/manage/toeic/exam-rounds/'.$round->id;
        $accesses = collect();
        foreach (range(1, 2) as $i) {
            $student = User::factory()->create(['role' => 'student', 'exam_track' => 'toeic']);
            $accesses->push(ExamAccess::create(array_diff_key($payload, ['name' => true]) + ['user_id' => $student->id, 'exam_round_id' => $round->id, 'created_by' => auth()->id()]));
        }
        $attempts = collect();
        foreach (range(1, 2) as $number) {
            $attempts->push($accesses->last()->attempts()->create([
                'user_id' => $accesses->last()->user_id, 'exam_id' => $exam->id,
                'attempt_number' => $number, 'started_at' => now(), 'expires_at' => now()->addHour(),
                'submitted_at' => now(), 'questions_snapshot' => [], 'answers' => [],
            ]));
        }
        $this->put($url, array_replace($payload, ['name' => 'Rejected', 'max_attempts' => 1]))->assertSessionHasErrors('max_attempts');
        $this->assertSame('Original', $round->fresh()->name);
        foreach ($accesses as $access) $this->assertEquals(3, $access->fresh()->max_attempts);

        $replacement = $this->exam();
        $schedule = array_replace($payload, ['name' => 'Updated', 'exam_id' => $replacement->id, 'exam_date' => now('Asia/Bangkok')->addDays(2)->toDateString()]);
        $duplicate = ExamAccess::create(array_diff_key($schedule, ['name' => true]) + ['user_id' => $accesses->last()->user_id, 'created_by' => auth()->id()]);
        $this->put($url, $schedule)->assertSessionHasErrors('exam_date');
        foreach ($accesses as $access) $this->assertEquals($exam->id, $access->fresh()->exam_id);
        $this->assertSame('Original', $round->fresh()->name);
        $duplicate->delete();

        $this->put($url, array_replace($schedule, ['exam_id' => $this->exam('vstep')->id]))->assertSessionHasErrors('exam_id');
        $this->put($url, array_replace($schedule, ['access_mode' => 'session', 'session_name' => 'Invalid', 'start_time' => '16:00', 'end_time' => '14:00']))->assertSessionHasErrors('end_time');
        $this->put($url, $schedule)->assertSessionHasNoErrors();
        foreach ($accesses as $access) $this->assertEquals($replacement->id, $access->fresh()->exam_id);
        foreach ($attempts as $attempt) {
            $this->assertSame($attempt->getRawOriginal(), $attempt->fresh()->getRawOriginal());
        }
        $this->assertSame(2, $accesses->last()->fresh()->used_attempts);
        $this->assertSame(1, $accesses->last()->fresh()->remaining_attempts);
        $this->put('/manage/vstep/exam-rounds/'.$round->id, $schedule)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'teacher', 'managed_tracks' => ['toeic']]))->put($url, $schedule)->assertForbidden();
    }

    public function test_round_students_are_scoped_searchable_and_admin_only(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $exam = $this->exam();
        $this->post('/manage/toeic/exam-rounds', ['name' => 'Roster', 'exam_id' => $exam->id, 'exam_date' => now('Asia/Bangkok')->addDay()->toDateString(), 'access_mode' => 'day', 'max_attempts' => 1]);
        $round = ExamRound::firstOrFail();
        $url = '/manage/toeic/exam-rounds/'.$round->id.'/students';
        $this->getJson($url)->assertOk()->assertJsonPath('total', 0);
        $this->post('/manage/toeic/users', ['name' => 'Roster Student', 'email' => 'ROSTER01', 'role' => 'student', 'exam_round_id' => $round->id, 'national_id' => '001234567890'])->assertSessionHasNoErrors();
        $this->getJson($url)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.user.national_id', '001234567890')->assertJsonMissingPath('data.0.user.password');
        $this->getJson($url.'?search=unmatched')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/manage/vstep/exam-rounds/'.$round->id.'/students')->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'teacher', 'managed_tracks' => ['toeic']]))->getJson($url)->assertForbidden();
    }

    private function exam(string $track = 'toeic'): Exam
    {
        $exam = Exam::create(['title' => 'Full test', 'exam_track' => $track, 'status' => 'published', 'duration_minutes' => 120, 'created_by' => auth()->id()]);
        foreach ([1, 5, 7] as $part) {
            $q = Question::create(['exam_track' => $track, 'part' => $part, 'content' => 'Question', 'options' => ['A' => 'One', 'B' => 'Two'], 'correct_option' => 'A', 'created_by' => auth()->id()]);
            $exam->questions()->attach($q->id, ['position' => $part]);
        }
        return $exam;
    }

    public function test_creating_account_with_round_grants_full_exam_and_preserves_login_without_consuming_attempt(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $exam = $this->exam();
        $this->post('/manage/toeic/exam-rounds', ['name' => 'October round', 'exam_id' => $exam->id, 'exam_date' => now('Asia/Bangkok')->toDateString(), 'access_mode' => 'day', 'max_attempts' => 2])->assertSessionHasNoErrors();
        $round = ExamRound::firstOrFail();
        $this->post('/manage/toeic/users', ['name' => 'Candidate', 'email' => 'TS100', 'role' => 'student', 'exam_round_id' => $round->id])->assertSessionHasNoErrors();
        $student = User::where('email', 'TS100')->firstOrFail();
        $access = ExamAccess::where('user_id', $student->id)->firstOrFail();
        $this->assertEquals($round->id, $access->exam_round_id);
        $this->assertEquals(2, $access->max_attempts);
        $this->get('/manage/toeic/users')->assertInertia(fn (Assert $page) => $page->has('exam_rounds', 1)->where('users.data.0.exam_accesses.0.round.name', 'October round'));
        $this->post('/logout');
        $this->post('/exam/toeic/login', ['email' => 'TS100', 'password' => '123456'])->assertRedirect('/exam/toeic');
        $this->get('/exam/toeic')->assertInertia(fn (Assert $page) => $page->where('accesses.0.round.name', 'October round'));
        $this->assertDatabaseCount('exam_attempts', 0);
        $this->post('/exam/toeic/accesses/'.$access->id.'/start')->assertSessionHasNoErrors();
        $this->assertCount(3, $access->attempts()->firstOrFail()->questions_snapshot);
        $this->actingAs($admin);
        for ($i = 0; $i < 2; $i++) $this->put('/manage/toeic/users/'.$student->id, ['name' => 'Candidate', 'role' => 'student', 'is_active' => true, 'exam_round_id' => $round->id])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('exam_accesses', 1);
        $this->assertDatabaseCount('exam_attempts', 1);
    }

    public function test_round_validation_and_assignment_are_scoped_and_atomic(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $exam = $this->exam('vstep');
        $payload = ['name' => 'Round', 'exam_id' => $exam->id, 'exam_date' => now('Asia/Bangkok')->toDateString(), 'access_mode' => 'session', 'session_name' => 'Morning', 'start_time' => '10:00', 'end_time' => '09:00', 'max_attempts' => 1];
        $this->post('/manage/toeic/exam-rounds', $payload)->assertSessionHasErrors(['exam_id', 'end_time']);
        $this->post('/manage/vstep/exam-rounds', array_replace($payload, ['access_mode' => 'day']))->assertSessionHasNoErrors();
        $round = ExamRound::firstOrFail();
        $account = ['name' => 'Candidate', 'email' => 'TS101', 'role' => 'student', 'exam_round_id' => $round->id];
        $this->post('/manage/toeic/users', $account)->assertSessionHasErrors('exam_round_id');
        $this->assertDatabaseMissing('users', ['email' => 'TS101']);
        $round->update(['exam_date' => now('Asia/Bangkok')->subDay()->toDateString()]);
        $this->post('/manage/vstep/users', $account)->assertSessionHasErrors('exam_round_id');
        $this->assertDatabaseMissing('users', ['email' => 'TS101']);
        $this->actingAs(User::factory()->create(['role' => 'teacher']));
        $this->post('/manage/toeic/exam-rounds', $payload)->assertForbidden();
    }

    public function test_round_list_keeps_expired_and_closed_rounds_visible_and_rejects_past_sessions(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-17 13:00:00', 'Asia/Bangkok'));
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $exam = $this->exam();
        $payload = ['name' => 'Morning', 'exam_id' => $exam->id, 'exam_date' => '2026-12-17', 'access_mode' => 'session', 'session_name' => 'Morning', 'start_time' => '08:00', 'end_time' => '10:00', 'max_attempts' => 1];
        $this->post('/manage/toeic/exam-rounds', $payload)->assertSessionHasErrors('end_time');
        $this->assertDatabaseCount('exam_rounds', 0);
        $this->post('/manage/toeic/exam-rounds', array_replace($payload, ['start_time' => '14:00', 'end_time' => '16:00']))->assertSessionHasNoErrors();
        $this->get('/manage/toeic/users')->assertInertia(fn (Assert $page) => $page->has('all_exam_rounds', 1)->where('all_exam_rounds.0.availability', 'available')->where('all_exam_rounds.0.accesses_count', 0));
        $exam->update(['status' => 'draft']);
        $this->get('/manage/toeic/users')->assertInertia(fn (Assert $page) => $page->has('exam_rounds', 0)->has('all_exam_rounds', 1)->where('all_exam_rounds.0.availability', 'closed'));
        $this->travel(1)->days();
        $this->get('/manage/toeic/users')->assertInertia(fn (Assert $page) => $page->has('all_exam_rounds', 1)->where('all_exam_rounds.0.availability', 'expired'));
    }

    public function test_account_can_be_created_first_then_assigned_and_expired_rounds_are_archived(): void
    {
        $this->travelTo(now()->setTime(6, 0));
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $exam = $this->exam();
        $this->post('/manage/toeic/users', ['name' => 'Candidate', 'email' => 'TS200', 'role' => 'student'])->assertSessionHasNoErrors();
        $student = User::where('email', 'TS200')->firstOrFail();
        $this->assertDatabaseCount('exam_accesses', 0);
        $round = ExamRound::create(['name' => 'Current round', 'exam_track' => 'toeic', 'exam_id' => $exam->id, 'exam_date' => now('Asia/Bangkok')->toDateString(), 'access_mode' => 'day', 'max_attempts' => 1, 'created_by' => $admin->id]);
        $this->put('/manage/toeic/users/'.$student->id, ['name' => $student->name, 'role' => 'student', 'is_active' => true, 'exam_round_id' => $round->id])->assertSessionHasNoErrors();
        $this->get('/manage/toeic/users')->assertInertia(fn (Assert $page) => $page->has('exam_rounds', 1)->where('users.data.0.exam_accesses.0.archived', false));
        $this->travel(1)->days();
        $this->get('/manage/toeic/users')->assertInertia(fn (Assert $page) => $page->has('exam_rounds', 0)->where('users.data.0.exam_accesses.0.archived', true));
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('exam_accesses', 1);
    }
}
