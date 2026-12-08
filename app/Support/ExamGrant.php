<?php

namespace App\Support;

use Illuminate\Validation\Rule;

class ExamGrant
{
    public static function rules(): array
    {
        return [
            'exam_id' => ['required', Rule::exists('exams', 'id')->where('status', 'published')->where('exam_track', ExamTrack::current())],
            'exam_date' => 'required|date_format:Y-m-d|after_or_equal:'.now('Asia/Bangkok')->toDateString(),
            'max_attempts' => 'required|integer|between:1,100',
            'access_mode' => 'required|in:day,session',
            'session_name' => 'exclude_unless:access_mode,session|required|string|max:255',
            'start_time' => 'exclude_unless:access_mode,session|required|date_format:H:i',
            'end_time' => 'exclude_unless:access_mode,session|required|date_format:H:i|after:start_time',
        ];
    }
}
