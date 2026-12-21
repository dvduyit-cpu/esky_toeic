<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\ExamAccess;
use App\Models\ExamAttempt;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ExamAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $student;

    private Exam $exam;

    private Question $question;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(3, 0)); // 10:00 in Vietnam.
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->student = User::factory()->create(['role' => 'student']);
        $this->exam = Exam::create(['title' => 'Reading test', 'duration_minutes' => 60, 'status' => 'published', 'created_by' => $this->admin->id]);
        $this->question = Question::create(['part' => 5, 'content' => 'Choose the correct answer.', 'options' => ['A' => 'One', 'B' => 'Two'], 'correct_option' => 'A', 'created_by' => $this->admin->id]);
        $this->exam->questions()->attach($this->question->id, ['position' => 1]);
    }

    private function grant(array $attributes = []): ExamAccess
    {
        return ExamAccess::create(array_merge(['user_id' => $this->student->id, 'exam_id' => $this->exam->id, 'exam_date' => '2026-10-15', 'access_mode' => 'day', 'max_attempts' => 1, 'created_by' => $this->admin->id], $attributes));
    }

    private function grantData(array $attributes = []): array
    {
        return array_merge(['user_id' => $this->student->id, 'exam_id' => $this->exam->id, 'exam_date' => '2026-10-15', 'access_mode' => 'day', 'max_attempts' => 2], $attributes);
    }

    public function test_preparation_does_not_start_timer_and_entry_starts_full_duration_once(): void
    {
        $this->exam->update(['duration_minutes' => 120]);
        $access = $this->grant();
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start')->assertRedirect();
        $attempt = ExamAttempt::firstOrFail();
        $this->assertNull($attempt->started_at);
        $snapshot = $attempt->questions_snapshot;
        $this->travel(15)->minutes();
        $this->get('/exam/attempts/'.$attempt->id)->assertInertia(fn (Assert $page) => $page->where('attempt.started_at', null));
        $this->putJson('/exam/attempts/'.$attempt->id.'/answers', ['answers' => [$this->question->id => 'A']])->assertStatus(409);
        $this->post('/exam/accesses/'.$access->id.'/start')->assertRedirect('/exam/attempts/'.$attempt->id);
        $this->assertDatabaseCount('exam_attempts', 1);
        // The prepared duration and question snapshot survive later admin changes.
        $this->exam->update(['duration_minutes' => 30]);
        $this->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertOk();
        $attempt->refresh();
        $this->assertTrue($attempt->started_at->equalTo(now()));
        $this->assertTrue($attempt->expires_at->equalTo(now()->addMinutes(120)));
        $deadline = $attempt->expires_at;
        $this->assertSame($snapshot, $attempt->questions_snapshot);
        $this->travel(5)->minutes();
        $this->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertOk();
        $this->get('/exam/attempts/'.$attempt->id)->assertOk();
        $this->assertTrue($attempt->fresh()->expires_at->equalTo($deadline));
        $this->putJson('/exam/attempts/'.$attempt->id.'/answers', ['answers' => [$this->question->id => 'A']])->assertOk();
    }

    public function test_entry_is_authorized_and_capped_by_session_close(): void
    {
        $access = $this->grant(['access_mode' => 'session', 'start_time' => '09:00', 'end_time' => '10:30']);
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start');
        $attempt = ExamAttempt::firstOrFail();
        $other = User::factory()->create(['role' => 'student']);
        $this->actingAs($other)->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertForbidden();
        $this->travel(10)->minutes();
        $this->actingAs($this->student)->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertOk();
        $this->assertTrue($attempt->fresh()->expires_at->equalTo($access->closesAt()));
        $this->travel(21)->minutes();
        $this->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertStatus(409);
    }

    public function test_exact_deadline_rejects_entry_and_answer_saves(): void
    {
        $access = $this->grant();
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start');
        $attempt = ExamAttempt::firstOrFail();
        $this->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertOk();
        $this->travelTo($attempt->fresh()->expires_at);
        $this->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertStatus(409);
        $this->putJson('/exam/attempts/'.$attempt->id.'/answers', ['answers' => [$this->question->id => 'A']])->assertStatus(409);
        $this->get('/exam/attempts/'.$attempt->id)->assertInertia(fn (Assert $page) => $page->where('attempt.submitted_at', fn ($value) => $value !== null));
    }

    public function test_prepared_attempt_cannot_enter_after_window_closes_or_access_is_revoked(): void
    {
        $access = $this->grant(['access_mode' => 'session', 'start_time' => '09:00', 'end_time' => '10:30']);
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start');
        $attempt = ExamAttempt::firstOrFail();
        $access->update(['is_active' => false]);
        $this->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertForbidden();
        $access->update(['is_active' => true]);
        $this->travel(31)->minutes();
        $this->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertStatus(409);
        $this->assertNull($attempt->fresh()->started_at);
    }

    public function test_bulk_grants_are_atomic_and_reject_duplicates_and_other_tracks(): void
    {
        $second = User::factory()->create(['role' => 'student', 'exam_track' => 'toeic']);
        $data = $this->grantData();
        unset($data['user_id']);
        $data['user_ids'] = [$this->student->id, $second->id];
        $this->actingAs($this->admin)->post('/manage/toeic/exam-accesses', $data)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('exam_accesses', 2);
        $third = User::factory()->create(['role' => 'student', 'exam_track' => 'toeic']);
        $data['user_ids'] = [$third->id, $second->id];
        $this->post('/manage/toeic/exam-accesses', $data)->assertSessionHasErrors('exam_date');
        $this->assertDatabaseMissing('exam_accesses', ['user_id' => $third->id]);
        $other = User::factory()->create(['role' => 'student', 'exam_track' => 'vstep']);
        $data['user_ids'] = [$third->id, $other->id];
        $this->post('/manage/toeic/exam-accesses', $data)->assertSessionHasErrors('user_ids.1');
        $data['user_ids'] = [$third->id, $third->id];
        $this->post('/manage/toeic/exam-accesses', $data)->assertSessionHasErrors('user_ids.0');
        $this->get('/manage/toeic/exam-accesses')->assertInertia(fn (Assert $page) => $page->has('granted_slots', 2));
    }

    public function test_account_creation_can_grant_a_session_and_rolls_back_invalid_schedule(): void
    {
        $data = ['name' => 'New candidate', 'email' => 'NEW001', 'role' => 'student', 'grant_now' => true,
            'exam_id' => $this->exam->id, 'exam_date' => '2026-10-15', 'access_mode' => 'session',
            'session_name' => 'Afternoon', 'start_time' => '14:00', 'end_time' => '16:00', 'max_attempts' => 2];
        $this->actingAs($this->admin)->post('/manage/toeic/users', $data)->assertSessionHasNoErrors();
        $user = User::where('email', 'NEW001')->firstOrFail();
        $this->assertDatabaseHas('exam_accesses', ['user_id' => $user->id, 'exam_id' => $this->exam->id, 'access_mode' => 'session', 'start_time' => '14:00:00', 'max_attempts' => 2]);
        $this->post('/manage/toeic/exam-accesses', $this->grantData(['user_id' => $user->id, 'access_mode' => 'session', 'session_name' => 'Afternoon', 'start_time' => '14:00', 'end_time' => '16:00']))->assertSessionHasErrors('exam_date');
        $data['email'] = 'NEW002';
        $data['end_time'] = '13:00';
        $this->post('/manage/toeic/users', $data)->assertSessionHasErrors('end_time');
        $this->assertDatabaseMissing('users', ['email' => 'NEW002']);
    }

    public function test_admin_disabled_shuffle_preserves_order_even_if_student_requests_shuffle(): void
    {
        foreach (range(1, 8) as $position) {
            $question = Question::create(['part' => 5, 'content' => 'Reading '.$position, 'options' => ['A' => 'One', 'B' => 'Two'], 'correct_option' => 'A', 'created_by' => $this->admin->id]);
            $this->exam->questions()->attach($question->id, ['position' => $position + 1]);
        }
        $original = $this->exam->questions()->pluck('questions.id')->all();
        $access = $this->grant(['max_attempts' => 2]);
        $this->actingAs($this->student);
        foreach ([[], ['shuffle_reading' => true]] as $data) {
            $this->post('/exam/accesses/'.$access->id.'/start', $data)->assertRedirect();
            $attempt = $access->attempts()->latest('id')->firstOrFail();
            $this->assertSame($original, array_column($attempt->questions_snapshot, 'id'));
            $attempt->finish();
        }
        $this->assertDatabaseCount('exam_attempts', 2);
    }

    public function test_only_exam_managers_can_change_reading_shuffle(): void
    {
        $url = '/manage/toeic/exams/'.$this->exam->id.'/shuffle-reading';
        $this->actingAs($this->admin)->put($url, ['shuffle_reading' => true])->assertSessionHasNoErrors();
        $this->assertTrue($this->exam->fresh()->shuffle_reading);
        $this->get('/manage/toeic/exams')->assertInertia(fn (Assert $page) => $page->where('exams.data.0.shuffle_reading', true));
        $this->put($url, ['shuffle_reading' => 'invalid'])->assertSessionHasErrors('shuffle_reading');
        $teacher = User::factory()->create(['role' => 'teacher']);
        $this->actingAs($teacher)->put($url, ['shuffle_reading' => false])->assertForbidden();
        $this->actingAs($this->student)->put($url, ['shuffle_reading' => false])->assertForbidden();
        $this->assertTrue($this->exam->fresh()->shuffle_reading);
        $this->actingAs($this->admin)->put($url, ['shuffle_reading' => false])->assertSessionHasNoErrors();
        $this->assertFalse($this->exam->fresh()->shuffle_reading);
    }

    public function test_admin_can_save_reading_shuffle_when_creating_an_exam(): void
    {
        $this->actingAs($this->admin)->post('/manage/toeic/exams', [
            'title' => 'Shuffled Reading', 'duration_minutes' => 120, 'shuffle_reading' => true,
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Exam::where('title', 'Shuffled Reading')->firstOrFail()->shuffle_reading);
    }

    public function test_reading_order_is_saved_once_and_scoring_uses_question_ids(): void
    {
        $reading = collect();
        foreach (range(1, 8) as $position) {
            $question = Question::create(['part' => 5, 'content' => 'Reading '.$position, 'options' => ['A' => 'Correct', 'B' => 'Incorrect'], 'correct_option' => 'A', 'created_by' => $this->admin->id]);
            $this->exam->questions()->attach($question->id, ['position' => $position + 1]);
            $reading->push($question);
        }
        $access = $this->grant();
        $this->actingAs($this->admin)->put('/manage/toeic/exams/'.$this->exam->id.'/shuffle-reading', ['shuffle_reading' => true])->assertSessionHasNoErrors();
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start', ['shuffle_reading' => false])->assertRedirect();
        $attempt = ExamAttempt::firstOrFail();
        $snapshot = $attempt->questions_snapshot;
        $this->assertEqualsCanonicalizing($this->exam->questions->pluck('id')->all(), array_column($snapshot, 'id'));
        $this->actingAs($this->admin)->put('/manage/toeic/exams/'.$this->exam->id.'/shuffle-reading', ['shuffle_reading' => false])->assertSessionHasNoErrors();
        $this->actingAs($this->student);
        $this->post('/exam/accesses/'.$access->id.'/start', ['shuffle_reading' => false])->assertRedirect('/exam/attempts/'.$attempt->id);
        $this->assertSame($snapshot, $attempt->fresh()->questions_snapshot);
        $this->assertDatabaseCount('exam_attempts', 1);
        $this->get('/exam/attempts/'.$attempt->id)->assertInertia(fn (Assert $page) => $page
            ->where('questions.0.id', $snapshot[0]['id'])->where('questions.8.id', $snapshot[8]['id'])->missing('questions.0.correct_option'));
        $this->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertOk();
        $answers = collect($snapshot)->mapWithKeys(fn ($question) => [$question['id'] => 'A'])->all();
        $this->post('/exam/attempts/'.$attempt->id.'/submit', ['answers' => $answers])->assertRedirect();
        $this->assertSame(9, $attempt->fresh()->correct_count);
    }

    public function test_partial_autosaves_merge_only_changed_answers_and_validate_question_ids(): void
    {
        $second = Question::create(['part' => 7, 'content' => 'Second question', 'options' => ['A' => 'First', 'B' => 'Second'], 'correct_option' => 'B', 'created_by' => $this->admin->id]);
        $this->exam->questions()->attach($second->id, ['position' => 2]);
        $access = $this->grant();
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start')->assertRedirect();
        $attempt = ExamAttempt::firstOrFail();
        $this->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertOk();
        $url = '/exam/attempts/'.$attempt->id.'/answers';
        $this->putJson($url, ['partial' => true, 'answers' => [$this->question->id => 'A']])->assertOk();
        $this->putJson($url, ['partial' => true, 'answers' => [$second->id => 'B']])->assertOk();
        $this->assertSame('A', $attempt->fresh()->answers[$this->question->id]);
        $this->assertSame('B', $attempt->fresh()->answers[$second->id]);
        $this->putJson($url, ['partial' => true, 'answers' => [999999 => 'A']])->assertUnprocessable();
        $this->putJson($url, ['partial' => true, 'answers' => [$this->question->id => null]])->assertOk();
        $this->assertNull($attempt->fresh()->answers[$this->question->id]);
        $this->assertSame('B', $attempt->fresh()->answers[$second->id]);
    }

    public function test_only_admin_can_grant_day_or_multiple_separate_sessions(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $this->actingAs($teacher)->post('/exam-accesses', $this->grantData())->assertForbidden();
        $this->actingAs($this->student)->post('/exam-accesses', $this->grantData())->assertForbidden();
        $this->actingAs($this->admin)->post('/exam-accesses', $this->grantData())->assertSessionHasNoErrors();
        $this->post('/exam-accesses', $this->grantData())->assertSessionHasErrors('exam_date');
        foreach ([['08:00', '10:00'], ['14:00', '16:00']] as [$start, $end]) {
            $this->post('/exam-accesses', $this->grantData(['access_mode' => 'session', 'session_name' => 'Ca '.$start, 'start_time' => $start, 'end_time' => $end]))->assertSessionHasNoErrors();
        }
        $this->post('/exam-accesses', $this->grantData(['access_mode' => 'session', 'session_name' => 'Duplicate', 'start_time' => '08:00', 'end_time' => '10:00']))->assertSessionHasErrors('exam_date');
        $this->assertDatabaseCount('exam_accesses', 3);
    }

    public function test_grants_reject_invalid_date_window_role_and_draft_exam(): void
    {
        $this->actingAs($this->admin);
        $this->post('/exam-accesses', $this->grantData(['exam_date' => '2026-10-14']))->assertSessionHasErrors('exam_date');
        $this->post('/exam-accesses', $this->grantData(['max_attempts' => 0]))->assertSessionHasErrors('max_attempts');
        $this->post('/exam-accesses', $this->grantData(['user_id' => $this->admin->id]))->assertSessionHasErrors('user_id');
        $this->post('/exam-accesses', $this->grantData(['access_mode' => 'session', 'session_name' => 'Invalid', 'start_time' => '12:00', 'end_time' => '10:00']))->assertSessionHasErrors('end_time');
        $this->exam->update(['status' => 'draft']);
        $this->post('/exam-accesses', $this->grantData())->assertSessionHasErrors('exam_id');
    }

    public function test_login_does_not_consume_attempt_and_reopening_active_attempt_is_idempotent(): void
    {
        $access = $this->grant();
        $this->actingAs($this->student)->get('/exam')->assertOk();
        $this->assertDatabaseCount('exam_attempts', 0);
        $this->post('/exam/accesses/'.$access->id.'/start')->assertRedirect('/exam/attempts/1');
        $this->post('/exam/accesses/'.$access->id.'/start')->assertRedirect('/exam/attempts/1');
        $this->assertDatabaseCount('exam_attempts', 1);
        $this->get('/exam/attempts/1')->assertInertia(fn (Assert $page) => $page->component('Candidate/Attempt')->has('questions', 1)->missing('questions.0.correct_option')->missing('attempt.questions_snapshot'));
    }

    public function test_renewed_grant_counts_only_new_attempts_and_charges_exactly_once(): void
    {
        $access = $this->grant(['max_attempts' => 6]);
        $this->actingAs($this->student);
        foreach (range(1, 6) as $_) {
            $this->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasNoErrors();
            $old = $access->attempts()->latest('id')->firstOrFail();
            $this->postJson('/exam/attempts/'.$old->id.'/enter')->assertOk();
            $this->post('/exam/attempts/'.$old->id.'/submit', ['answers' => [$this->question->id => 'A']]);
        }
        $this->actingAs($this->admin)->put('/exam-accesses/'.$access->id, [
            'max_attempts' => 7, 'renew_attempts' => true, 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, $access->fresh()->used_attempts);
        $this->assertSame(7, $access->fresh()->remaining_attempts);
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasNoErrors();
        $attempt = $access->attempts()->latest('id')->firstOrFail();
        $this->assertSame(1, $access->fresh()->used_attempts);
        $this->assertSame(6, $access->fresh()->remaining_attempts);
        $this->post('/exam/accesses/'.$access->id.'/start')->assertRedirect('/exam/attempts/'.$attempt->id);
        $this->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertOk();
        $this->putJson('/exam/attempts/'.$attempt->id.'/answers', ['answers' => [$this->question->id => 'A']])->assertOk();
        $this->post('/exam/attempts/'.$attempt->id.'/submit', ['answers' => [$this->question->id => 'A']]);
        $this->post('/exam/attempts/'.$attempt->id.'/submit', ['answers' => []]);
        $this->get('/exam/attempts/'.$attempt->id)->assertInertia(fn (Assert $page) => $page
            ->where('retake.used_attempts', 1)->where('retake.max_attempts', 7)
            ->where('retake.remaining_attempts', 6)->where('retake.can_start', true));
        $this->get('/exam')->assertInertia(fn (Assert $page) => $page
            ->where('accesses.0.used_attempts', 1)->where('accesses.0.remaining_attempts', 6)
            ->where('accesses.0.attempts_count', 7));
        $this->actingAs($this->admin)->put('/exam-accesses/'.$access->id, [
            'max_attempts' => 7, 'renew_attempts' => false, 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, $access->fresh()->used_attempts);
        $this->assertSame(6, $access->fresh()->remaining_attempts);
        $this->assertSame(1, $old->fresh()->correct_count);
        $this->actingAs($this->student);
        foreach (range(1, 6) as $_) {
            $this->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasNoErrors();
            $next = $access->attempts()->latest('id')->firstOrFail();
            $this->post('/exam/attempts/'.$next->id.'/submit', ['answers' => []]);
        }
        $this->assertSame(7, $access->fresh()->used_attempts);
        $this->assertSame(0, $access->fresh()->remaining_attempts);
        $this->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasErrors('access');
        $this->assertDatabaseCount('exam_attempts', 13);
    }

    public function test_admin_can_grant_one_fresh_attempt_despite_a_larger_history(): void
    {
        $access = $this->grant(['max_attempts' => 3]);
        $this->actingAs($this->student);
        foreach (range(1, 3) as $_) {
            $this->post('/exam/accesses/'.$access->id.'/start');
            $attempt = $access->attempts()->latest('id')->firstOrFail();
            $this->post('/exam/attempts/'.$attempt->id.'/submit', ['answers' => []]);
        }
        $this->actingAs($this->admin)->put('/exam-accesses/'.$access->id, [
            'max_attempts' => 1, 'renew_attempts' => true, 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, $access->fresh()->remaining_attempts);
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasNoErrors();
        $this->assertSame(0, $access->fresh()->remaining_attempts);
        $this->assertDatabaseCount('exam_attempts', 4);
    }

    public function test_receipt_shows_remaining_attempt_and_refreshes_after_admin_increases_limit(): void
    {
        $access = $this->grant(['max_attempts' => 7]);
        $this->actingAs($this->student);
        foreach (range(1, 6) as $_) {
            $this->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasNoErrors();
            $attempt = $access->attempts()->latest('id')->firstOrFail();
            $this->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertOk();
            $this->post('/exam/attempts/'.$attempt->id.'/submit', ['answers' => [$this->question->id => 'A']])->assertRedirect();
        }
        $receipt = '/exam/attempts/'.$attempt->id;
        $this->get($receipt)->assertInertia(fn (Assert $page) => $page
            ->where('retake.used_attempts', 6)->where('retake.max_attempts', 7)
            ->where('retake.remaining_attempts', 1)->where('retake.can_start', true));
        $this->get('/exam')->assertInertia(fn (Assert $page) => $page
            ->where('accesses.0.attempts_count', 6)->where('accesses.0.max_attempts', 7));
        $this->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasNoErrors();
        $seventh = $access->attempts()->latest('id')->firstOrFail();
        $this->get($receipt)->assertInertia(fn (Assert $page) => $page
            ->where('retake.active_attempt_id', $seventh->id)->where('retake.can_start', false));
        $this->post('/exam/attempts/'.$seventh->id.'/submit', ['answers' => []]);
        $this->get($receipt)->assertInertia(fn (Assert $page) => $page
            ->where('retake.remaining_attempts', 0)->where('retake.can_start', false));
        $this->actingAs($this->admin)->put('/exam-accesses/'.$access->id, ['max_attempts' => 8, 'is_active' => true])->assertSessionHasNoErrors();
        $this->actingAs($this->student)->get($receipt, [
            'X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Candidate/Attempt', 'X-Inertia-Partial-Data' => 'retake',
            'X-Inertia-Version' => \Inertia\Inertia::getVersion(),
        ])->assertOk()->assertJsonPath('props.retake.remaining_attempts', 1)->assertJsonPath('props.retake.can_start', true);
        $this->assertDatabaseCount('exam_attempts', 7);
        $this->assertSame(1, $attempt->fresh()->correct_count);
    }

    public function test_receipt_does_not_offer_retake_outside_the_access_window_or_when_revoked(): void
    {
        $access = $this->grant(['max_attempts' => 2]);
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start');
        $attempt = $access->attempts()->firstOrFail();
        $this->post('/exam/attempts/'.$attempt->id.'/submit', ['answers' => []]);
        foreach ([['exam_date' => '2026-10-14'], ['exam_date' => '2026-10-16'], ['exam_date' => '2026-10-15', 'is_active' => false]] as $values) {
            $access->update($values);
            $this->get('/exam/attempts/'.$attempt->id)->assertInertia(fn (Assert $page) => $page
                ->where('retake.remaining_attempts', 1)->where('retake.is_available', false)->where('retake.can_start', false));
        }
    }

    public function test_completed_attempt_consumes_quota_and_admin_can_increase_it(): void
    {
        $access = $this->grant();
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start');
        $this->postJson('/exam/attempts/1/enter')->assertOk();
        $this->post('/exam/attempts/1/submit', ['answers' => [$this->question->id => 'A']])->assertRedirect('/exam/attempts/1');
        $this->post('/exam/attempts/1/submit', ['answers' => [$this->question->id => 'B']]);
        $this->assertSame(1, ExamAttempt::first()->correct_count);
        $this->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasErrors('access');
        $this->actingAs($this->admin)->put('/exam-accesses/'.$access->id, ['max_attempts' => 2, 'is_active' => true])->assertSessionHasNoErrors();
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start')->assertRedirect('/exam/attempts/2');
        $this->actingAs($this->admin)->put('/exam-accesses/'.$access->id, ['max_attempts' => 1, 'is_active' => true])->assertSessionHasErrors('max_attempts');
    }

    public function test_admin_can_reschedule_and_allow_a_retake_without_changing_old_results(): void
    {
        $access = $this->grant();
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start');
        $attempt = $access->attempts()->firstOrFail();
        $this->postJson('/exam/attempts/'.$attempt->id.'/enter')->assertOk();
        $this->post('/exam/attempts/'.$attempt->id.'/submit', ['answers' => [$this->question->id => 'A']]);
        $this->actingAs($this->admin)->put('/exam-accesses/'.$access->id, [
            'exam_date' => '2026-10-16', 'max_attempts' => 2, 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame('2026-10-16', $access->fresh()->exam_date->toDateString());
        $this->assertSame(1, $attempt->fresh()->correct_count);
        $this->assertNotNull($attempt->fresh()->submitted_at);
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasErrors('access');
        $this->travel(1)->days();
        $this->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasNoErrors();
        $this->assertSame(2, $access->attempts()->count());
        $this->assertSame(2, $access->attempts()->latest('id')->first()->attempt_number);
    }

    public function test_rescheduling_rejects_past_dates_duplicates_invalid_sessions_and_non_admins(): void
    {
        $access = $this->grant();
        $payload = ['exam_date' => '2026-10-16', 'max_attempts' => 2, 'is_active' => true];
        $this->actingAs($this->student)->put('/exam-accesses/'.$access->id, $payload)->assertForbidden();
        $teacher = User::factory()->create(['role' => 'teacher']);
        $this->actingAs($teacher)->put('/exam-accesses/'.$access->id, $payload)->assertForbidden();
        $this->actingAs($this->admin)->put('/exam-accesses/'.$access->id, array_replace($payload, ['exam_date' => '2026-10-14']))->assertSessionHasErrors('exam_date');
        $this->grant(['exam_date' => '2026-10-16']);
        $this->put('/exam-accesses/'.$access->id, $payload)->assertSessionHasErrors('exam_date');
        $session = $payload + ['access_mode' => 'session', 'session_name' => 'Ca chiều', 'start_time' => '14:00', 'end_time' => '13:00'];
        $this->put('/exam-accesses/'.$access->id, $session)->assertSessionHasErrors('end_time');
        $this->put('/exam-accesses/'.$access->id, array_replace($session, ['end_time' => '16:00']))->assertSessionHasNoErrors();
        $this->assertSame('14:00:00', $access->fresh()->start_time);
        $this->assertSame('session', $access->fresh()->access_mode);
        $this->assertSame('2026-10-16', $access->fresh()->exam_date->toDateString());
    }

    public function test_student_cannot_use_other_accounts_or_access_answer_keys(): void
    {
        $access = $this->grant();
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start');
        $other = User::factory()->create(['role' => 'student']);
        $this->actingAs($other)->post('/exam/accesses/'.$access->id.'/start')->assertForbidden();
        $this->get('/exam/attempts/1')->assertForbidden();
        $this->putJson('/exam/attempts/1/answers', ['answers' => []])->assertForbidden();
        $this->post('/exam/attempts/1/submit', ['answers' => []])->assertForbidden();
        $this->get('/exam')->assertInertia(fn (Assert $page) => $page->has('accesses', 0)->has('attempts', 0));
    }

    public function test_date_session_window_and_revocation_are_enforced_on_server(): void
    {
        $this->actingAs($this->student);
        foreach ([['exam_date' => '2026-10-14'], ['exam_date' => '2026-10-16'], ['is_active' => false], ['access_mode' => 'session', 'start_time' => '11:00', 'end_time' => '12:00'], ['access_mode' => 'session', 'start_time' => '08:00', 'end_time' => '10:00']] as $attributes) {
            $access = $this->grant($attributes);
            $this->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasErrors('access');
        }
        $this->assertDatabaseCount('exam_attempts', 0);
        $access = $this->grant(['access_mode' => 'session', 'start_time' => '09:00', 'end_time' => '10:30']);
        $this->post('/exam/accesses/'.$access->id.'/start');
        $this->assertTrue(ExamAttempt::first()->expires_at->equalTo(now()->addMinutes(30)));
        $access->update(['is_active' => false]);
        $this->putJson('/exam/attempts/1/answers', ['answers' => []])->assertForbidden();
    }

    public function test_expired_attempt_rejects_new_answers_and_grades_saved_answers_only(): void
    {
        $access = $this->grant();
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start');
        $this->postJson('/exam/attempts/1/enter')->assertOk();
        $this->putJson('/exam/attempts/1/answers', ['answers' => [$this->question->id => 'A']])->assertOk();
        $this->putJson('/exam/attempts/1/answers', ['answers' => [99999 => 'A']])->assertUnprocessable();
        $this->question->update(['correct_option' => 'B']);
        $this->travel(61)->minutes();
        $this->putJson('/exam/attempts/1/answers', ['answers' => [$this->question->id => 'B']])->assertStatus(409);
        $this->post('/exam/attempts/1/submit', ['answers' => [$this->question->id => 'B']])->assertRedirect();
        $attempt = ExamAttempt::first();
        $this->assertSame(1, $attempt->correct_count);
        $this->assertSame('A', $attempt->answers[$this->question->id]);
        $this->assertNotNull($attempt->submitted_at);
        $this->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasErrors('access');
    }

    public function test_day_access_uses_vietnam_date_and_caps_time_at_midnight(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 15)->setTime(16, 50));
        $access = $this->grant();
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start')->assertRedirect();
        $this->assertSame('2026-10-15 16:59:59', ExamAttempt::first()->expires_at->format('Y-m-d H:i:s'));
        $this->travel(11)->minutes();
        $this->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasErrors('access');
    }

    public function test_empty_exam_cannot_be_published_or_started(): void
    {
        $this->exam->questions()->detach();
        $this->exam->update(['status' => 'draft']);
        $this->actingAs($this->admin)->put('/exams/'.$this->exam->id.'/status', ['status' => 'published'])->assertSessionHasErrors('status');
        $this->exam->update(['status' => 'published']);
        $access = $this->grant();
        $this->actingAs($this->student)->post('/exam/accesses/'.$access->id.'/start')->assertSessionHasErrors('access');
        $this->assertDatabaseCount('exam_attempts', 0);
    }
}
