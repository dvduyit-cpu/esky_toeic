<?php

namespace Tests\Unit;

use App\Models\Question;
use App\Support\ReadingQuestionOrder;
use PHPUnit\Framework\TestCase;

class ReadingQuestionOrderTest extends TestCase
{
    public function test_shuffling_keeps_parts_listening_and_passage_questions_together(): void
    {
        $questions = collect();
        $id = 1;
        foreach (range(1, 7) as $part) {
            foreach (range(1, 6) as $offset) {
                $question = new Question;
                $question->id = $id++;
                $question->part = $part;
                $question->question_group_id = $part >= 6 ? $part * 100 + (int) ceil($offset / 2) : null;
                $questions->push($question);
            }
        }
        $originalIds = $questions->pluck('id')->all();
        foreach (range(1, 10) as $_) {
            $shuffled = ReadingQuestionOrder::shuffle($questions);
            $this->assertEqualsCanonicalizing($originalIds, $shuffled->pluck('id')->all());
            $this->assertSame($questions->pluck('part')->all(), $shuffled->pluck('part')->all());
            $this->assertSame(array_slice($originalIds, 0, 24), $shuffled->take(24)->pluck('id')->all());
            foreach ($questions->where('part', '>=', 6)->groupBy('question_group_id') as $group) {
                $positions = $shuffled->filter(fn ($question) => $question->question_group_id === $group->first()->question_group_id);
                $this->assertSame($group->pluck('id')->all(), $positions->pluck('id')->all());
                $this->assertSame(1, $positions->keys()->last() - $positions->keys()->first());
            }
        }
        $this->assertSame($originalIds, $questions->pluck('id')->all());
    }
}
