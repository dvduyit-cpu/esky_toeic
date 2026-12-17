<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\ExamAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BulkDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function grant(User $admin, User $student): ExamAccess
    {
        $exam = Exam::create(['title' => 'Exam', 'exam_track' => 'toeic', 'status' => 'draft', 'duration_minutes' => 120, 'created_by' => $admin->id]);
        return ExamAccess::create(['user_id' => $student->id, 'exam_id' => $exam->id, 'exam_date' => now()->toDateString(), 'access_mode' => 'day', 'max_attempts' => 1, 'created_by' => $admin->id]);
    }

    public function test_bulk_lock_preserves_history_and_enforces_scope_and_self_protection(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $students = User::factory()->count(2)->create(['role' => 'student', 'exam_track' => 'toeic']);
        $other = User::factory()->create(['role' => 'student', 'exam_track' => 'vstep']);
        $access = $this->grant($admin, $students[0]);
        $attempt = $access->attempts()->create(['attempt_number' => 1, 'started_at' => now(), 'expires_at' => now()->addHour(), 'questions_snapshot' => [], 'answers' => []]);
        $url = '/manage/toeic/users/bulk-lock';
        $ids = $students->pluck('id')->all();
        $this->actingAs($students[0])->put($url, ['ids' => $ids, 'type' => 'student'])->assertForbidden();
        $this->actingAs($admin)->put($url, ['ids' => [$ids[0], $other->id], 'type' => 'student'])->assertNotFound();
        $this->assertTrue($students[0]->fresh()->is_active);
        $this->put($url, ['ids' => $ids, 'type' => 'student'])->assertSessionHasNoErrors();
        foreach ($students as $student) $this->assertFalse($student->fresh()->is_active);
        $this->assertTrue($other->fresh()->is_active);
        $this->assertModelExists($access);
        $this->assertModelExists($attempt);
        $teacher = User::factory()->create(['role' => 'teacher']);
        $this->put('/users/bulk-lock', ['ids' => [$admin->id, $teacher->id], 'type' => 'staff'])->assertSessionHasErrors('lock');
        $this->assertTrue($admin->fresh()->is_active);
        $this->assertTrue($teacher->fresh()->is_active);
    }

    public function test_bulk_users_enforces_scope_role_and_history_atomically(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $students = User::factory()->count(2)->create(['role' => 'student', 'exam_track' => 'toeic']);
        $other = User::factory()->create(['role' => 'student', 'exam_track' => 'vstep']);
        $url = '/manage/toeic/users/bulk';
        $ids = $students->pluck('id')->all();
        $this->actingAs($students[0])->delete($url, ['ids' => $ids, 'type' => 'student'])->assertForbidden();
        $this->actingAs($admin)->delete($url, ['ids' => [$ids[0], $other->id], 'type' => 'student'])->assertNotFound();
        $this->assertModelExists($students[0]);
        $access = $this->grant($admin, $students[1]);
        $this->delete($url, ['ids' => $ids, 'type' => 'student'])->assertSessionHasErrors('delete');
        $this->assertModelExists($students[0]);
        $this->assertModelExists($students[1]);
        $access->delete();
        $this->delete($url, ['ids' => $ids, 'type' => 'student'])->assertSessionHasNoErrors();
        foreach ($students as $student) $this->assertModelMissing($student);
        $this->assertModelExists($other);
        $this->delete('/users/bulk', ['ids' => [$admin->id], 'type' => 'staff'])->assertSessionHasErrors('delete');
        $this->assertModelExists($admin);
    }

    public function test_bulk_accesses_preserves_attempts_and_rejects_invalid_selections(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $student = User::factory()->create(['role' => 'student', 'exam_track' => 'toeic']);
        $first = $this->grant($admin, $student);
        $second = $this->grant($admin, $student);
        $attempt = $second->attempts()->create(['attempt_number' => 1, 'started_at' => now(), 'expires_at' => now()->addHour(), 'questions_snapshot' => [], 'answers' => []]);
        $url = '/manage/toeic/exam-accesses/bulk';
        $ids = [$first->id, $second->id];
        $this->actingAs($admin)->delete($url, ['ids' => []])->assertSessionHasErrors('ids');
        $this->delete($url, ['ids' => [$first->id, $first->id]])->assertSessionHasErrors('ids.0');
        $this->delete('/manage/vstep/exam-accesses/bulk', ['ids' => $ids])->assertNotFound();
        $this->delete($url, ['ids' => $ids])->assertSessionHasErrors('delete');
        $this->assertModelExists($first);
        $this->assertModelExists($second);
        $this->assertModelExists($attempt);
        $this->delete($url, ['ids' => [$first->id]])->assertSessionHasNoErrors();
        $this->assertModelMissing($first);
        $this->assertModelExists($second);
    }

    public function test_explicit_student_deletion_removes_history_but_preserves_exam_and_other_students(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $student = User::factory()->create(['role' => 'student', 'exam_track' => 'toeic']);
        $other = User::factory()->create(['role' => 'student', 'exam_track' => 'toeic']);
        $access = $this->grant($admin, $student);
        $examId = $access->exam_id;
        $otherAccess = ExamAccess::create(['user_id' => $other->id, 'exam_id' => $examId, 'exam_date' => now()->toDateString(), 'access_mode' => 'day', 'max_attempts' => 1, 'created_by' => $admin->id]);
        $attempt = $access->attempts()->create(['attempt_number' => 1, 'started_at' => now(), 'expires_at' => now()->addHour(), 'questions_snapshot' => [], 'answers' => []]);
        $this->actingAs($admin)->delete('/manage/toeic/users/bulk', ['ids' => [$student->id], 'type' => 'student', 'delete_history' => true])->assertSessionHasNoErrors();
        $this->assertModelMissing($student);
        $this->assertModelMissing($access);
        $this->assertModelMissing($attempt);
        $this->assertModelExists($other);
        $this->assertModelExists($otherAccess);
        $this->assertDatabaseHas('exams', ['id' => $examId]);
        $this->delete('/manage/toeic/users/'.$other->id, ['delete_history' => true])->assertSessionHasNoErrors();
        $this->assertModelMissing($other);
        $this->assertModelMissing($otherAccess);
        $this->delete('/users/bulk', ['ids' => [$admin->id], 'type' => 'staff', 'delete_history' => true])->assertSessionHasErrors('delete');
        $this->assertModelExists($admin);
    }
}
