<?php

namespace App\Support;

use App\Models\ExamAttempt;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class AttemptMerger
{
    public const PART_SIZES = [1 => 6, 2 => 25, 3 => 39, 4 => 30, 5 => 30, 6 => 16, 7 => 54];

    /** The caller must authorize and lock the submitted source attempts in a transaction. */
    public static function create(Collection $attempts, array $parts, int $actor): ExamAttempt
    {
        if ($attempts->count() < 2
            || $attempts->pluck('access.user_id')->unique()->count() !== 1
            || $attempts->pluck('access.exam_id')->unique()->count() !== 1
            || $attempts->contains(fn ($a) => ! $a->submitted_at || $a->merge_sources !== null || $a->access->exam->exam_track !== 'toeic')) {
            throw ValidationException::withMessages(['ids' => 'Chỉ ghép các lượt thi gốc đã nộp của cùng một thí sinh và cùng đề TOEIC.']);
        }
        if (count(array_unique($parts)) < 2) {
            throw ValidationException::withMessages(['parts' => 'Hãy chọn Part từ ít nhất hai lượt thi khác nhau.']);
        }
        $sources = $attempts->keyBy('id');
        $questions = [];
        $answers = [];
        $provenance = [];
        foreach (self::PART_SIZES as $part => $expectedCount) {
            $source = $sources->get($parts[$part] ?? null);
            if (! $source) {
                throw ValidationException::withMessages(['parts.'.$part => 'Part '.$part.' phải lấy từ một bài đã tích chọn.']);
            }
            $items = collect($source->questions_snapshot)->filter(fn ($q) => (int) ($q['part'] ?? 0) === $part)->values();
            if ($items->count() !== $expectedCount || $items->contains(fn ($q) => ($q['kind'] ?? 'mcq') !== 'mcq' || ! in_array($q['correct_option'] ?? null, ['A', 'B', 'C', 'D'], true))) {
                throw ValidationException::withMessages(['parts.'.$part => 'Part '.$part.' trong lượt được chọn phải có đủ '.$expectedCount.' câu trắc nghiệm và đáp án đúng.']);
            }
            $partCorrect = 0;
            foreach ($items as $position => $question) {
                $originalId = $question['id'];
                $answer = $source->answers[$originalId] ?? null;
                // IDs stay unique even if different snapshots reused a question in another Part.
                $question['id'] = 'merge-'.$source->id.'-'.$part.'-'.$position;
                $question['source_question_id'] = $originalId;
                $question['source_attempt_id'] = $source->id;
                $questions[] = $question;
                if (filled($answer)) {
                    $answers[$question['id']] = $answer;
                }
                if ($answer === $question['correct_option']) {
                    $partCorrect++;
                }
            }
            $provenance[$part] = ['attempt_id' => $source->id, 'attempt_number' => $source->attempt_number,
                'submitted_at' => $source->submitted_at->toIso8601String(), 'question_count' => $items->count(), 'correct_count' => $partCorrect];
        }
        $base = $sources->get($parts[1]);
        $result = ExamAttempt::create([
            'exam_access_id' => $base->exam_access_id, 'attempt_number' => null,
            'questions_snapshot' => $questions, 'answers' => $answers,
            'merge_sources' => $provenance, 'merged_by' => $actor, 'graded_by' => $actor,
            'started_at' => null, 'expires_at' => now(), 'submitted_at' => now(),
        ]);
        $result->calculateScore();

        return $result;
    }
}
