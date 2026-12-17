<?php

use App\Models\Exam;
use App\Models\Question;
use App\Models\QuestionGroup;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$directory = storage_path('app/imports/ets-2026-test-2');
$data = json_decode(file_get_contents($directory.'/parsed.json'), true, flags: JSON_THROW_ON_ERROR);
$matches = Exam::where('exam_track', 'toeic')->where(function ($query) use ($data) {
    $query->where('title', $data['title'])->orWhere('title', 'ETS TOEIC 2026 - Test 2');
})->get();
if (! in_array('--import', $argv, true)) {
    echo $matches->map(fn ($exam) => ['id' => $exam->id, 'title' => $exam->title, 'status' => $exam->status, 'questions' => $exam->questions()->count(), 'accesses' => DB::table('exam_accesses')->where('exam_id', $exam->id)->count()])->toJson(JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
    exit;
}
if ($matches->count() > 1) throw new RuntimeException('Multiple matching exams; no changes made.');
if (array_column($data['questions'], 'number') !== range(1, 200)) throw new RuntimeException('Expected 200 ordered questions.');
foreach ($data['groups'] as $group) {
    if ($group['media_path'] && ! is_file(storage_path('app/public/'.$group['media_path']))) throw new RuntimeException('Missing media.');
}
foreach ($data['questions'] as $row) {
    if (! filled($row['options'][$row['correct_option']] ?? null) || ($row['group'] && ! isset($data['groups'][$row['group']]))) throw new RuntimeException('Invalid question '.$row['number']);
}
$admin = DB::table('users')->where('role', 'admin')->orderBy('id')->value('id');
if (! $admin) throw new RuntimeException('Administrator required.');
$summary = DB::transaction(function () use ($matches, $data, $admin, $directory) {
    $exam = $matches->first();
    if ($exam) {
        $exam = Exam::whereKey($exam->id)->lockForUpdate()->firstOrFail();
        if ($exam->questions()->exists()) throw new RuntimeException('Exam already has questions; existing content preserved.');
        $backup = ['exam' => $exam->toArray(), 'accesses' => DB::table('exam_accesses')->where('exam_id', $exam->id)->get()];
        if (file_put_contents($directory.'/before-import-'.now()->format('Ymd-His').'.json', json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) === false) throw new RuntimeException('Backup failed.');
    } else {
        $exam = Exam::create(['title' => $data['title'], 'exam_track' => 'toeic', 'duration_minutes' => 120, 'status' => 'draft', 'created_by' => $admin]);
    }
    $groups = [];
    foreach ($data['groups'] as $key => $row) {
        $groups[$key] = QuestionGroup::create(['exam_track' => 'toeic', 'part' => $row['part'], 'title' => 'ETS 2026 Test 2 · '.$row['title'], 'passage' => $row['passage'] ?: null, 'media_path' => $row['media_path'], 'created_by' => $admin])->id;
    }
    foreach ($data['questions'] as $row) {
        $question = Question::create([
            'exam_track' => 'toeic', 'part' => $row['part'], 'kind' => 'mcq', 'skill' => $row['part'] <= 4 ? 'listening' : 'reading',
            'content' => $row['number'].'. '.$row['content'], 'options' => $row['options'], 'correct_option' => $row['correct_option'],
            'question_group_id' => $row['group'] ? $groups[$row['group']] : null,
            'difficulty' => 'medium', 'status' => 'draft', 'max_points' => 1, 'created_by' => $admin,
        ]);
        $exam->questions()->attach($question->id, ['position' => $row['number']]);
    }
    $saved = $exam->questions()->with('group')->get();
    if ($saved->count() !== 200 || $saved->pluck('pivot.position')->all() !== range(1, 200)) throw new RuntimeException('Incomplete import.');
    foreach ($saved as $i => $question) {
        $row = $data['questions'][$i];
        if ($question->content !== $row['number'].'. '.$row['content'] || $question->options !== $row['options'] || $question->correct_option !== $row['correct_option']) throw new RuntimeException('Verification failed.');
    }
    return ['id' => $exam->id, 'title' => $exam->title, 'status' => $exam->status, 'questions' => $saved->count(), 'parts' => $saved->groupBy('part')->map->count(), 'groups' => count($groups), 'missing_audio' => true];
});
echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
