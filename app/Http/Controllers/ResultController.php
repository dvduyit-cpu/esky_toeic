<?php

namespace App\Http\Controllers;

use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamRound;
use App\Support\AttemptMerger;
use App\Support\AttemptPdf;
use App\Support\AttemptPdfArchive;
use App\Support\ExamTrack;
use App\Support\ExcelFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ResultController extends Controller
{
    private function owner(ExamAttempt $attempt): void
    {
        abort_unless(auth()->user()->role === 'admin' || $attempt->access->exam->created_by === auth()->id(), 403);
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'exam_id' => ['nullable', Rule::exists('exams', 'id')->where('exam_track', ExamTrack::current())],
            'exam_round_id' => ['nullable', Rule::exists('exam_rounds', 'id')->where('exam_track', ExamTrack::current())],
            'exam_round_ids' => ['nullable', 'array', 'max:200'],
            'exam_round_ids.*' => ['required', 'integer', 'distinct', Rule::exists('exam_rounds', 'id')->where('exam_track', ExamTrack::current())],
            'search' => ['nullable', 'string', 'max:200'],
            'per_page' => ['nullable', 'integer', 'in:10,20,50,100'],
        ]);
    }

    private function resultQuery(array $filters)
    {
        $roundIds = $filters['exam_round_ids'] ?? (isset($filters['exam_round_id']) ? [$filters['exam_round_id']] : []);

        return ExamAttempt::whereHas('access.exam', fn ($q) => $q->where('exam_track', ExamTrack::current())->when(auth()->user()->role === 'teacher', fn ($q) => $q->where('created_by', auth()->id())))
            ->when($filters['exam_id'] ?? null, fn ($q, $id) => $q->whereHas('access', fn ($q) => $q->where('exam_id', $id)))
            ->when($roundIds, fn ($q, $ids) => $q->whereHas('access', fn ($q) => $q->whereIn('exam_round_id', $ids)))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->whereHas('access.user', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'))))
            ->with('access.user:id,name,email', 'access.exam:id,title,exam_track', 'access.round:id,name')->latest()->orderByDesc('id');
    }

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $results = $this->resultQuery($filters)->paginate($filters['per_page'] ?? 20)->withQueryString()->through(fn ($attempt) => $attempt->only(['id', 'attempt_number', 'answers', 'submitted_at', 'correct_count', 'total_points', 'graded_at', 'manual_scores', 'listening_result', 'reading_result', 'toeic_total_score', 'merge_sources', 'merge_description']) + ['student' => $attempt->access->user, 'exam' => $attempt->access->exam, 'questions' => $attempt->questions_snapshot]);

        return Inertia::render('Results', [
            'results' => $results, 'filters' => $filters,
            'exams' => Exam::where('exam_track', ExamTrack::current())->when(auth()->user()->role === 'teacher', fn ($q) => $q->where('created_by', auth()->id()))->orderBy('title')->get(['id', 'title']),
            'exam_rounds' => ExamRound::where('exam_track', ExamTrack::current())->whereHas('exam', fn ($q) => $q->when(auth()->user()->role === 'teacher', fn ($q) => $q->where('created_by', auth()->id())))->orderByDesc('exam_date')->get(['id', 'name']),
        ]);
    }

    public function export(Request $request)
    {
        $query = $this->resultQuery($this->filters($request));
        $rows = (function () use ($query) {
            $number = 0;
            foreach ($query->lazy(100) as $attempt) {
                $statistics = $attempt->answer_statistics;
                $counts = [$statistics['answered'], $statistics['unanswered']];
                if (ExamTrack::current() === 'toeic') {
                    foreach (range(1, 7) as $part) {
                        $counts[] = $statistics['parts'][$part]['answered'] ?? 0;
                        $counts[] = $statistics['parts'][$part]['unanswered'] ?? 0;
                    }
                }
                yield [++$number, $attempt->access->user->name, $attempt->access->user->email,
                    $attempt->access->round?->name, $attempt->access->exam->title, $attempt->merge_sources ? 'Ghép' : $attempt->attempt_number,
                    $attempt->started_at?->timezone('Asia/Bangkok')->format('d/m/Y H:i:s'),
                    $attempt->submitted_at?->timezone('Asia/Bangkok')->format('d/m/Y H:i:s'),
                    $attempt->merge_sources ? 'Đã ghép' : (! $attempt->submitted_at ? 'Đang làm' : ($attempt->graded_at ? 'Đã chấm' : 'Chờ chấm')),
                    $attempt->submitted_at ? $attempt->correct_count : null,
                    $attempt->graded_at ? $attempt->total_points : null,
                    $attempt->listening_result['correct'] ?? null, $attempt->listening_result['scaled'] ?? null,
                    $attempt->reading_result['correct'] ?? null, $attempt->reading_result['scaled'] ?? null,
                    $attempt->toeic_total_score, ...$counts, $attempt->merge_sources ? 'Kết quả ghép' : 'Bài thi gốc', $attempt->merge_description];
            }
        })();

        $headers = ['STT', 'Họ và tên', 'Số báo danh / Tên đăng nhập', 'Khóa thi', 'Đề thi', 'Lượt thi', 'Bắt đầu (UTC+7)', 'Nộp bài (UTC+7)', 'Trạng thái', 'Tổng câu đúng', 'Điểm theo câu', 'Câu nghe đúng', 'Listening /495', 'Câu đọc đúng', 'Reading /495', 'Tổng TOEIC /990', 'Tổng câu đã làm', 'Tổng câu chưa làm'];
        if (ExamTrack::current() === 'toeic') {
            foreach (range(1, 7) as $part) {
                $headers[] = 'Part '.$part.' - Đã làm';
                $headers[] = 'Part '.$part.' - Chưa làm';
            }
        }
        $headers[] = 'Loại kết quả';
        $headers[] = 'Nguồn ghép theo Part';

        return ExcelFiles::download('ket-qua-'.ExamTrack::current().'-'.now('Asia/Bangkok')->format('Ymd-His').'.xlsx', $headers, $rows);
    }

    public function bulkPdf(Request $request)
    {
        $filters = $this->filters($request);
        $data = $request->validate([
            'ids' => ['sometimes', 'required', 'array', 'min:1'],
            'ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'format' => ['sometimes', 'required', 'in:pdf,zip'],
        ]);
        $query = $this->resultQuery($filters)->whereNotNull('submitted_at');
        if (isset($data['ids'])) {
            $query->whereKey($data['ids']);
        }
        $attempts = $query->get();
        if (isset($data['ids'])) {
            abort_unless($attempts->count() === count($data['ids']), 422, 'Có bài làm chưa nộp, không thuộc bộ lọc hoặc bạn không có quyền xuất.');
        }
        abort_if($attempts->isEmpty(), 422, 'Không có bài làm đã nộp phù hợp để xuất PDF.');

        if (($data['format'] ?? 'pdf') === 'zip') {
            $archive = AttemptPdfArchive::create($attempts);

            return response()->download($archive, 'ket-qua-'.ExamTrack::current().'-'.now('Asia/Bangkok')->format('Ymd-His').'.zip', [
                'Content-Type' => 'application/zip',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ])->deleteFileAfterSend(true);
        }

        return response(AttemptPdf::renderMany($attempts), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="ket-qua-'.ExamTrack::current().'-'.now('Asia/Bangkok')->format('Ymd-His').'.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function grade(Request $request, ExamAttempt $examAttempt)
    {
        $this->owner($examAttempt);
        abort_unless($examAttempt->submitted_at, 422);
        $data = $request->validate(['scores' => 'required|array', 'scores.*' => 'required|numeric|min:0']);
        $manual = collect($examAttempt->questions_snapshot)->filter(fn ($q) => ($q['kind'] ?? 'mcq') !== 'mcq')->keyBy('id');
        if (count($data['scores']) !== $manual->count()) {
            throw ValidationException::withMessages(['scores' => 'Cần chấm đủ các câu tự luận và bài nói.']);
        }
        foreach ($data['scores'] as $id => $score) {
            if (! $manual->has($id) || $score > (float) ($manual[$id]['max_points'] ?? 1)) {
                throw ValidationException::withMessages(['scores' => 'Điểm phải nằm trong điểm tối đa của từng câu.']);
            }
        }
        DB::transaction(function () use ($examAttempt, $data) {
            $attempt = ExamAttempt::whereKey($examAttempt->id)->lockForUpdate()->firstOrFail();
            $attempt->manual_scores = $data['scores'];
            $attempt->graded_by = auth()->id();
            $attempt->calculateScore();
        });

        return back()->with('success', 'Đã lưu điểm chấm bài.');
    }

    public function merge(Request $request)
    {
        abort_unless(ExamTrack::current() === 'toeic', 404);
        $rules = [
            'ids' => ['required', 'array', 'min:2', 'max:20'],
            'ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'parts' => ['required', 'array:1,2,3,4,5,6,7', 'size:7'],
        ];
        foreach (range(1, 7) as $part) {
            $rules['parts.'.$part] = ['required', 'integer', 'min:1'];
        }
        $data = $request->validate($rules);
        $result = DB::transaction(function () use ($data) {
            $attempts = $this->resultQuery([])->whereKey($data['ids'])->whereNull('merge_sources')->whereNotNull('submitted_at')->lockForUpdate()->get();
            if ($attempts->count() !== count($data['ids'])) {
                throw ValidationException::withMessages(['ids' => 'Có bài chưa nộp, là kết quả ghép hoặc bạn không có quyền sử dụng.']);
            }

            return AttemptMerger::create($attempts, $data['parts'], auth()->id());
        });

        return back()->with('success', 'Đã lưu kết quả ghép #'.$result->id.'. Điểm Listening, Reading và tổng TOEIC đã được tính lại.');
    }

    public function pdf(Request $request, ExamAttempt $examAttempt)
    {
        $this->owner($examAttempt);
        abort_unless($examAttempt->submitted_at, 422, 'Chỉ xuất PDF khi thí sinh đã nộp bài.');
        $examAttempt->loadMissing('access.user', 'access.exam', 'access.round');
        $filename = 'bai-lam-'.$examAttempt->id.'.pdf';

        return response(AttemptPdf::render($examAttempt), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function recording(ExamAttempt $examAttempt, string $questionId)
    {
        $this->owner($examAttempt);
        $path = $examAttempt->recordings[$questionId] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Content-Disposition' => 'inline']);
    }
}
