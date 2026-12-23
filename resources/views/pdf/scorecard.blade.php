<!DOCTYPE html>
<html lang="vi">
<head><meta charset="utf-8"><title>Bảng điểm #{{ $attempt->id }}</title>
<style>
@page { size:A4 portrait; margin:24px 26px 30px; }
body { font-family:'DejaVu Sans',sans-serif; font-size:9px; line-height:1.2; color:#111827; }
h1 { font-size:17px; margin:6px 0; text-align:center; }
.brand { font-size:10px; font-weight:bold; }
.meta { width:100%; border-collapse:collapse; margin:6px 0; table-layout:fixed; }
.meta td { padding:3px 4px; overflow-wrap:break-word; vertical-align:top; }
.summary { border:1px solid #9ca3af; padding:6px; margin:6px 0; }
.legend { margin:6px 0; font-size:8px; }
.columns { width:100%; border-collapse:collapse; table-layout:fixed; }
.column { width:25%; padding:0 3px; vertical-align:top; }
.answers { width:100%; border-collapse:collapse; table-layout:fixed; font-size:8px; }
.answers th, .answers td { border:1px solid #9ca3af; padding:1px; text-align:center; line-height:1; }
.answers th { background:#e5e7eb; font-size:7px; }
.answers .part { text-align:left; font-weight:bold; background:#edf2f7; padding:3px; }
.correct { color:#123f80; font-weight:bold; }
.incorrect { color:#c01823; font-weight:bold; }
.key { color:#000; font-weight:bold; }
.footer { font-size:7px; color:#4b5563; margin-top:7px; }
</style></head>
<body>
<div class="brand">{{ $branding['software_name'] }} @if($branding['organization_name']) · {{ $branding['organization_name'] }} @endif</div>
<h1>{{ $attempt->merge_sources ? 'BẢNG ĐIỂM GHÉP TOEIC' : 'BẢNG ĐIỂM CÁ NHÂN TOEIC' }}</h1>
<table class="meta">
<tr><td><strong>Họ tên:</strong> {{ $attempt->access->user->name }}</td><td><strong>Tài khoản / SBD:</strong> {{ $attempt->access->user->email }}</td></tr>
<tr><td><strong>Đề thi:</strong> {{ $attempt->access->exam->title }}</td><td><strong>Khóa thi:</strong> {{ $attempt->access->round?->name ?? '—' }}</td></tr>
<tr><td><strong>Mã bài:</strong> #{{ $attempt->id }} · {{ $attempt->merge_sources ? 'Kết quả ghép' : 'Lượt '.$attempt->attempt_number }}</td><td><strong>{{ $attempt->merge_sources ? 'Ghép lúc:' : 'Nộp bài:' }}</strong> {{ $attempt->submitted_at->timezone('Asia/Bangkok')->format('d/m/Y H:i') }} (UTC+7)</td></tr>
</table>
<div class="summary">
@php $statistics = $attempt->answer_statistics; @endphp
<strong>Số câu đúng: {{ $attempt->correct_count }} / {{ count($attempt->questions_snapshot) }}</strong>
 · Đã làm: <strong>{{ $statistics['answered'] }}</strong> · Chưa làm: <strong>{{ $statistics['unanswered'] }}</strong>
@foreach(['Listening' => $attempt->listening_result, 'Reading' => $attempt->reading_result] as $name => $section)
@if($section)<br>{{ $name }}: <strong>{{ $section['correct'] }} / {{ $section['total'] }}</strong> câu đúng · Điểm: <strong>{{ $section['scaled'] !== null ? $section['scaled'].' / 495' : 'Chưa quy đổi' }}</strong>@endif
@endforeach
@if($attempt->toeic_total_score !== null)<br><strong>Tổng TOEIC: {{ $attempt->toeic_total_score }} / 990</strong>@endif
</div>
<div class="legend"><span class="correct">Xanh đậm / Đ: đúng</span> · <span class="incorrect">Đỏ / S: sai; — / B: bỏ trống</span> · <span class="key">ĐA: đáp án đúng (đen)</span></div>
@php
    $questions = collect($attempt->questions_snapshot)->values();
    $answers = $attempt->answers ?? [];
    $partTotals = $questions->groupBy(fn ($q) => $q['part'] ?? '?')->map(fn ($items) => $items->filter(fn ($q) => filled($answers[$q['id']] ?? null) && ($answers[$q['id']] ?? null) === ($q['correct_option'] ?? null))->count().' / '.$items->count());
@endphp
<table class="columns"><tr>
@foreach($questions->chunk(50) as $column)
<td class="column"><table class="answers">
<thead><tr><th>Câu</th><th>Chọn</th><th>ĐA</th><th>Đ/S</th></tr></thead>
<tbody>
@php $previousPart = null; @endphp
@foreach($column as $index => $question)
@php
    $part = $question['part'] ?? '?';
    $answer = $answers[$question['id']] ?? null;
    $correct = filled($answer) && $answer === ($question['correct_option'] ?? null);
@endphp
@if($part !== $previousPart)
<tr><td colspan="4" class="part">Part {{ $part }} · {{ $partTotals[$part] }} đúng<br>Đã làm: {{ $statistics['parts'][$part]['answered'] }} · Chưa làm: {{ $statistics['parts'][$part]['unanswered'] }}</td></tr>
@endif
<tr data-question="{{ $index + 1 }}"><td>{{ $index + 1 }}</td><td class="{{ $correct ? 'correct' : 'incorrect' }}">{{ filled($answer) ? $answer : '—' }}</td><td class="key">{{ $question['correct_option'] ?? '—' }}</td><td class="{{ $correct ? 'correct' : 'incorrect' }}">{{ $correct ? 'Đ' : (filled($answer) ? 'S' : 'B') }}</td></tr>
@php $previousPart = $part; @endphp
@endforeach
</tbody></table></td>
@endforeach
</tr></table>
<div class="footer">@if($attempt->merge_sources)Nguồn ghép: {{ $attempt->merge_description }}<br>@endif Điểm và đáp án theo bài làm đã lưu · Xuất lúc {{ $exportedAt->format('d/m/Y H:i') }} (UTC+7).</div>
</body></html>
