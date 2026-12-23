<?php

namespace App\Support;

use App\Models\SoftwareSetting;
use Dompdf\Dompdf;
use Dompdf\Options;

/** Draw the fixed A4 grid directly to avoid constructing thousands of HTML table frames. */
final class ToeicScorecardPdf
{
    public static function render(iterable $attempts): string
    {
        $options = new Options;
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setIsFontSubsettingEnabled(true);
        $options->setFontCache(storage_path('framework/cache'));
        $pdf = new Dompdf($options);
        $pdf->setPaper('A4');
        $canvas = $pdf->getCanvas();
        $metrics = $pdf->getFontMetrics();
        $regular = $metrics->getFont('DejaVu Sans');
        $bold = $metrics->getFont('DejaVu Sans', 'bold');
        $black = [0, 0, 0];
        $blue = [0.07, 0.25, 0.5];
        $red = [0.75, 0.09, 0.14];
        $border = [0.6, 0.64, 0.7];
        $branding = SoftwareSetting::current();
        $exportedAt = now('Asia/Bangkok')->format('d/m/Y H:i');

        // Bound every field to its cell, including long names and exam titles.
        $text = function ($x, $y, $value, $width, $size = 8, $color = [0, 0, 0], $strong = false) use ($canvas, $metrics, $regular, $bold) {
            $value = preg_replace('/\s+/u', ' ', (string) $value);
            $font = $strong ? $bold : $regular;
            while ($size > 6 && $metrics->getTextWidth($value, $font, $size) > $width) {
                $size -= 0.25;
            }
            if ($metrics->getTextWidth($value, $font, $size) > $width) {
                while (mb_strlen($value) > 0 && $metrics->getTextWidth($value.'…', $font, $size) > $width) {
                    $value = mb_substr($value, 0, -1);
                }
                $value .= '…';
            }
            $canvas->text($x, $y, $value, $font, $size, $color);
        };

        $page = 0;
        foreach ($attempts as $attempt) {
            if ($page++ > 0) {
                $canvas->new_page();
            }
            $questions = array_values($attempt->questions_snapshot ?? []);
            $answers = $attempt->answers ?? [];
            $statistics = $attempt->answer_statistics;
            $correctByPart = [];
            foreach ($questions as $question) {
                if (filled($answers[$question['id']] ?? null) && ($answers[$question['id']] ?? null) === ($question['correct_option'] ?? null)) {
                    $part = $question['part'] ?? '?';
                    $correctByPart[$part] = ($correctByPart[$part] ?? 0) + 1;
                }
            }
            $text(24, 20, $branding['software_name'].' · '.($branding['organization_name'] ?? ''), 547, 9, $blue, true);
            $text(147, 40, $attempt->merge_sources ? 'BẢNG ĐIỂM GHÉP TOEIC' : 'BẢNG ĐIỂM CÁ NHÂN TOEIC', 410, 15, $black, true);
            $text(24, 67, 'Họ tên: '.$attempt->access->user->name, 266, 9, $black, true);
            $text(303, 67, 'Tài khoản / SBD: '.$attempt->access->user->email, 268);
            $text(24, 86, 'Đề thi: '.$attempt->access->exam->title, 547);
            $text(24, 105, 'Khóa thi: '.($attempt->access->round?->name ?? '—'), 547);
            $text(24, 124, 'Mã bài: #'.$attempt->id.($attempt->merge_sources ? ' · Kết quả ghép' : ' · Lượt '.$attempt->attempt_number), 266);
            $text(303, 124, ($attempt->merge_sources ? 'Ghép lúc: ' : 'Nộp: ').$attempt->submitted_at?->timezone('Asia/Bangkok')->format('d/m/Y H:i').' (UTC+7)', 268);
            $text(24, 145, 'Số câu đúng: '.$attempt->correct_count.' / '.count($questions).' · Đã làm: '.$statistics['answered'].' · Chưa làm: '.$statistics['unanswered'], 547, 9, $black, true);
            $sections = [];
            foreach (['Listening' => $attempt->listening_result, 'Reading' => $attempt->reading_result] as $name => $section) {
                if ($section) {
                    $sections[] = $name.': '.$section['correct'].'/'.$section['total'].' đúng · '.($section['scaled'] !== null ? $section['scaled'].'/495' : 'Chưa quy đổi');
                }
            }
            $text(24, 164, implode('    |    ', $sections), 547);
            $text(24, 182, 'Tổng TOEIC: '.($attempt->toeic_total_score !== null ? $attempt->toeic_total_score.' / 990' : 'Chưa quy đổi'), 547, 9, $blue, true);

            foreach (range(1, 7) as $part) {
                $x = 24 + ($part - 1) * 78;
                $counts = $statistics['parts'][$part] ?? ['total' => 0, 'answered' => 0, 'unanswered' => 0];
                $canvas->filled_rectangle($x, 205, 78, 51, [0.94, 0.96, 0.98]);
                $canvas->rectangle($x, 205, 78, 51, $border, 0.4);
                $text($x + 4, 208, 'Part '.$part.' · '.($correctByPart[$part] ?? 0).'/'.$counts['total'].' đúng', 70, 7, $blue, true);
                $text($x + 4, 224, 'Đã làm: '.$counts['answered'], 70, 7);
                $text($x + 4, 239, 'Chưa làm: '.$counts['unanswered'], 70, 7);
            }
            $text(24, 262, 'Xanh đậm / Đ: đúng', 155, 7, $blue);
            $text(180, 262, 'Đỏ / S: sai; — / B: bỏ trống', 215, 7, $red);
            $text(400, 262, 'ĐA: đáp án đúng (đen)', 170, 7);

            foreach (array_chunk($questions, 50) as $column => $rows) {
                $x = 24 + $column * 138;
                $y = 279;
                $widths = [28, 25, 28, 26, 25];
                $canvas->filled_rectangle($x, $y, 132, 13, [0.89, 0.92, 0.95]);
                $canvas->rectangle($x, $y, 132, 13, $border, 0.4);
                $offset = 0;
                foreach (['Câu', 'Part', 'Chọn', 'ĐA', 'Đ/S'] as $i => $label) {
                    $text($x + $offset + 3, $y + 2, $label, $widths[$i] - 5, 7, $black, true);
                    $offset += $widths[$i];
                }
                $y += 13;
                foreach ($rows as $row => $question) {
                    $answer = $answers[$question['id']] ?? null;
                    $correct = filled($answer) && $answer === ($question['correct_option'] ?? null);
                    $color = $correct ? $blue : $red;
                    if ($row === 0 || ($question['part'] ?? '?') !== ($rows[$row - 1]['part'] ?? '?')) {
                        $canvas->filled_rectangle($x, $y, 132, 9.8, [0.94, 0.96, 0.98]);
                    }
                    $canvas->rectangle($x, $y, 132, 9.8, $border, 0.35);
                    $questionIndex = $column * 50 + $row;
                    if ($questionIndex > 0 && ($question['part'] ?? '?') !== ($questions[$questionIndex - 1]['part'] ?? '?')) {
                        $canvas->line($x, $y, $x + 132, $y, $blue, 1.5);
                    }
                    $offset = 0;
                    $values = [$column * 50 + $row + 1, $question['part'] ?? '?', filled($answer) ? $answer : '—', $question['correct_option'] ?? '—', $correct ? 'Đ' : (filled($answer) ? 'S' : 'B')];
                    foreach ($values as $i => $value) {
                        $text($x + $offset + 4, $y + 0.4, $value, $widths[$i] - 6, 7, in_array($i, [2, 4], true) ? $color : $black, $i >= 2);
                        $offset += $widths[$i];
                        if ($i < 4) {
                            $canvas->line($x + $offset, $y, $x + $offset, $y + 9.8, $border, 0.35);
                        }
                    }
                    $y += 9.8;
                }
            }
            if ($attempt->merge_sources) {
                $description = collect($attempt->merge_sources)->map(fn ($source, $part) => 'P'.$part.': L'.$source['attempt_number'].' (#'.$source['attempt_id'].')')->implode('; ');
                $text(24, 789, 'Nguồn ghép: '.$description, 547, 6.5);
            }
            $text(24, 805, 'Điểm và đáp án theo bài làm đã lưu · Xuất lúc '.$exportedAt.' (UTC+7).', 450, 7);
        }
        $canvas->page_text(510, 812, '{PAGE_NUM} / {PAGE_COUNT}', $regular, 7);

        return $canvas->output();
    }
}
