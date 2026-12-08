<?php

namespace App\Support;

use Illuminate\Support\Collection;

class ReadingQuestionOrder
{
    public static function shuffle(Collection $questions): Collection
    {
        $parts = $questions->filter(fn ($question) => in_array((int) $question->part, [5, 6, 7], true))
            ->groupBy(fn ($question) => (int) $question->part)
            ->map(fn ($part) => $part
                ->groupBy(fn ($question) => $question->question_group_id
                    ? 'group:'.$question->question_group_id : 'question:'.$question->id)
                ->shuffle()->flatten(1)->values());

        // Replace only Reading slots; retain passage order inside each group.
        return $questions->map(function ($question) use ($parts) {
            $part = (int) $question->part;
            return $parts->has($part) ? $parts->get($part)->shift() : $question;
        });
    }
}
