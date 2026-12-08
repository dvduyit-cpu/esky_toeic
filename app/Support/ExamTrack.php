<?php

namespace App\Support;

final class ExamTrack
{
    public static function all(bool $english = false): array
    {
        if ($english) {
            return [
                'toeic' => ['slug' => 'toeic', 'name' => 'TOEIC', 'description' => 'Listening & Reading · Parts 1–7'],
                'vstep' => ['slug' => 'vstep', 'name' => 'VSTEP', 'description' => 'Listening · Reading · Writing · Speaking'],
                'course' => ['slug' => 'course', 'name' => 'Course Exams', 'description' => 'Subject-based exams and question banks'],
            ];
        }
        return [
            'toeic' => ['slug' => 'toeic', 'name' => 'TOEIC', 'description' => 'Listening & Reading · Ngân hàng câu hỏi Part 1–7'],
            'vstep' => ['slug' => 'vstep', 'name' => 'VSTEP', 'description' => 'Nghe · Đọc · Viết · Nói'],
            'course' => ['slug' => 'course', 'name' => 'Thi kết thúc môn', 'description' => 'Đề thi và ngân hàng câu hỏi theo môn học'],
        ];
    }

    public static function current(): string
    {
        return request()->attributes->get('exam_track', 'toeic');
    }

    public static function adminBase(): string
    {
        return request()->attributes->get('admin_base', '');
    }

    public static function candidateBase(): string
    {
        return request()->attributes->get('candidate_base', '/exam');
    }

    public static function context(bool $english = false): array
    {
        return self::all($english)[self::current()] + ['admin_base' => self::adminBase(), 'candidate_base' => self::candidateBase()];
    }
}
