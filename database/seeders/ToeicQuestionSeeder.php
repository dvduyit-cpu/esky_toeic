<?php

namespace Database\Seeders;

use App\Models\Exam;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class ToeicQuestionSeeder extends Seeder
{
    protected int $testNumber = 1;

    public function run(): void
    {
        $slug = 'ets-2026-test-'.$this->testNumber;
        $path = database_path('seeders/data/toeic-'.$slug.'.json');
        if (! is_file($path)) {
            throw new \RuntimeException('Thiếu '.$path.'. Upload đầy đủ gói seed.');
        }
        $data = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        Validator::make($data, [
            'title' => 'required|string|max:255', 'groups' => 'required|array',
            'questions' => 'required|array|size:200',
            'questions.*.number' => 'required|integer|between:1,200',
            'questions.*.part' => 'required|integer|between:1,7',
            'questions.*.content' => 'required|string', 'questions.*.options' => 'required|array',
            'questions.*.correct_option' => 'required|in:A,B,C,D',
        ])->validate();
        if (array_column($data['questions'], 'number') !== range(1, 200)) {
            throw new \RuntimeException('Dữ liệu phải có đủ 200 câu, theo đúng thứ tự 1–200.');
        }
        $admin = User::where('role', 'admin')->orderBy('id')->first();
        if (! $admin) {
            throw new \RuntimeException('Chưa có admin. Chạy php artisan db:seed để tạo admin và nhập đề.');
        }
        $created = DB::transaction(function () use ($admin, $data, $slug) {
            User::whereKey($admin->id)->lockForUpdate()->firstOrFail();
            $existing = Exam::where('exam_track', 'toeic')->where('title', $data['title'])->first();
            if ($existing) {
                if ($existing->questions()->count() !== 200) {
                    throw new \RuntimeException('Đã có đề cùng tên nhưng chưa đủ 200 câu. Giữ nguyên dữ liệu hiện tại; cần kiểm tra đề trước khi nhập lại.');
                }
                return false;
            }
            foreach ($data['groups'] as $group) {
                $media = $group['media_path'] ?? null;
                if ($media && (! preg_match('~\Aexam-media/'.preg_quote($slug, '~').'/[a-zA-Z0-9_-]+\.(png|jpg|jpeg|webp)\z~', $media) || ! Storage::disk('public')->exists($media))) {
                    throw new \RuntimeException('Thiếu ảnh: storage/app/public/'.$media.'. Upload và giải nén đầy đủ thư mục ảnh trước khi chạy seed.');
                }
            }
            $groups = [];
            foreach ($data['groups'] as $key => $row) {
                $groups[$key] = QuestionGroup::create([
                    'exam_track' => 'toeic', 'part' => $row['part'], 'title' => 'ETS 2026 Test '.$this->testNumber.' · '.$row['title'],
                    'passage' => $row['passage'] ?: null, 'media_path' => $row['media_path'], 'created_by' => $admin->id,
                ])->id;
            }
            $exam = Exam::create([
                'exam_track' => 'toeic', 'title' => $data['title'], 'duration_minutes' => 120,
                'status' => 'draft', 'created_by' => $admin->id,
                'description' => 'Đề 200 câu Part 1–7, kèm đáp án và tư liệu ảnh. Chưa kèm audio Listening.',
            ]);
            $positions = [];
            foreach ($data['questions'] as $row) {
                if (! filled($row['options'][$row['correct_option']] ?? null) || ($row['group'] && ! isset($groups[$row['group']]))) {
                    throw new \RuntimeException('Đáp án hoặc nhóm tư liệu không hợp lệ tại câu '.$row['number'].'.');
                }
                $question = Question::create([
                    'exam_track' => 'toeic', 'part' => $row['part'], 'kind' => 'mcq',
                    'skill' => $row['part'] <= 4 ? 'listening' : 'reading',
                    'content' => $row['number'].'. '.$row['content'], 'options' => $row['options'],
                    'correct_option' => $row['correct_option'], 'question_group_id' => $row['group'] ? $groups[$row['group']] : null,
                    'difficulty' => 'medium', 'status' => 'draft', 'max_points' => 1, 'created_by' => $admin->id,
                ]);
                $positions[$question->id] = ['position' => $row['number']];
            }
            $exam->questions()->attach($positions);
            return true;
        });
        $this->command?->info($created
            ? $data['title'].': Đã nhập 200 câu, đủ Part 1–7, đáp án và ảnh. Đề ở trạng thái bản nháp.'
            : $data['title'].': Đã có đủ 200 câu; không nhập trùng hoặc ghi đè.');
    }
}
