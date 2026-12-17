<?php

namespace App\Http\Controllers;

use App\Models\Exam;
use App\Models\ExamAccess;
use App\Models\User;
use App\Support\ExamTrack;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ExamAccessController extends Controller
{
    private function admin(): void
    {
        abort_unless(auth()->user()->role === 'admin', 403);
    }

    public function index(Request $request): Response
    {
        $this->admin();
        $filters = $request->validate(['search' => 'nullable|string|max:255', 'date' => 'nullable|date_format:Y-m-d']);

        return Inertia::render('ExamAccesses', [
            'accesses' => ExamAccess::whereHas('exam', fn ($query) => $query->where('exam_track', ExamTrack::current()))->with(['user:id,name,email,is_active', 'exam:id,title,status', 'round:id,name'])
                ->withCount('attempts')->with(['attempts' => fn ($query) => $query->select('id', 'exam_access_id', 'attempt_number', 'started_at', 'submitted_at', 'correct_count')->latest()])
                ->when($filters['date'] ?? null, fn ($query, $date) => $query->whereDate('exam_date', $date))
                ->when($filters['search'] ?? null, fn ($query, $search) => $query->whereHas('user', fn ($user) => $user->where(fn ($names) => $names->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'))))
                ->latest()->paginate(15)->withQueryString(),
            'students' => User::where('exam_track', ExamTrack::current())->where('role', 'student')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'email']),
            'exams' => Exam::where('exam_track', ExamTrack::current())->where('status', 'published')->withCount('questions')->orderBy('title')->get(['id', 'title']),
            'granted_slots' => ExamAccess::whereHas('exam', fn ($q) => $q->where('exam_track', ExamTrack::current()))->whereDate('exam_date', '>=', now('Asia/Bangkok')->toDateString())->get(['user_id', 'exam_id', 'exam_date', 'access_mode', 'start_time'])->each(fn ($slot) => $slot->setAppends([])),
            'filters' => $filters,
            'today' => now('Asia/Bangkok')->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->admin();
        $studentRule = Rule::exists('users', 'id')->where('role', 'student')->where('is_active', true)->where('exam_track', ExamTrack::current());
        $data = $request->validate(\App\Support\ExamGrant::rules() + [
            'user_id' => ['required_without:user_ids', 'nullable', 'integer', $studentRule],
            'user_ids' => ['required_without:user_id', 'array', 'min:1', 'max:1000'],
            'user_ids.*' => ['required', 'integer', 'distinct', $studentRule],
        ]);
        $ids = $data['user_ids'] ?? [$data['user_id']];
        sort($ids);
        unset($data['user_ids'], $data['user_id']);
        if ($data['access_mode'] === 'session') {
            $data['start_time'] .= ':00';
            $data['end_time'] .= ':00';
        }
        DB::transaction(function () use ($data, $ids) {
            foreach ($ids as $id) {
                $data['user_id'] = $id;
                User::whereKey($id)->lockForUpdate()->firstOrFail();
                if (ExamAccess::where('user_id', $data['user_id'])->where('exam_id', $data['exam_id'])->whereDate('exam_date', $data['exam_date'])->where('access_mode', $data['access_mode'])->when($data['access_mode'] === 'session', fn ($query) => $query->where('start_time', $data['start_time']))->exists()) {
                    throw ValidationException::withMessages(['exam_date' => 'Đã cấp đề thi này theo ngày hoặc ca đã chọn. Hãy chỉnh sửa lượt thi hiện có.']);
                }
                ExamAccess::create($data + ['created_by' => auth()->id()]);
            }
        });

        return back()->with('success', 'Đã cấp quyền thi theo ngày và số lượt.');
    }

    public function update(Request $request, ExamAccess $examAccess): RedirectResponse
    {
        $this->admin();
        $mode = $request->input('access_mode', $examAccess->access_mode);
        if ($mode === 'session' && $examAccess->access_mode === 'session') {
            $request->mergeIfMissing([
                'session_name' => $examAccess->session_name,
                'start_time' => substr($examAccess->start_time, 0, 5),
                'end_time' => substr($examAccess->end_time, 0, 5),
            ]);
        }
        $data = $request->validate([
            'max_attempts' => 'required|integer|between:1,100',
            'renew_attempts' => 'sometimes|boolean',
            'is_active' => 'required|boolean',
            'exam_date' => ['sometimes', 'required', 'date_format:Y-m-d', Rule::when($request->input('exam_date', $examAccess->exam_date->toDateString()) !== $examAccess->exam_date->toDateString(), 'after_or_equal:'.now('Asia/Bangkok')->toDateString())],
            'access_mode' => 'sometimes|required|in:day,session',
            'session_name' => [Rule::excludeIf($mode !== 'session'), 'required', 'string', 'max:255'],
            'start_time' => [Rule::excludeIf($mode !== 'session'), 'required', 'date_format:H:i'],
            'end_time' => [Rule::excludeIf($mode !== 'session'), 'required', 'date_format:H:i', 'after:start_time'],
        ]);
        if ($mode === 'session') {
            $data['start_time'] .= ':00';
            $data['end_time'] .= ':00';
        } else {
            $data += ['session_name' => null, 'start_time' => null, 'end_time' => null];
        }
        DB::transaction(function () use ($data, $examAccess) {
            User::whereKey($examAccess->user_id)->lockForUpdate()->firstOrFail();
            $access = ExamAccess::whereKey($examAccess->id)->lockForUpdate()->firstOrFail();
            $date = $data['exam_date'] ?? $access->exam_date->toDateString();
            $mode = $data['access_mode'] ?? $access->access_mode;
            $start = $data['start_time'] ?? $access->start_time;
            if (ExamAccess::where('user_id', $access->user_id)->where('exam_id', $access->exam_id)
                ->whereKeyNot($access->id)->whereDate('exam_date', $date)->where('access_mode', $mode)
                ->when($mode === 'session', fn ($query) => $query->where('start_time', $start))->exists()) {
                throw ValidationException::withMessages(['exam_date' => 'Đã có quyền thi cho đề này vào ngày hoặc ca đã chọn.']);
            }
            $renew = $data['renew_attempts'] ?? false;
            unset($data['renew_attempts']);
            if ($renew) {
                $data['quota_start_count'] = $access->attempts()->count();
            }
            if (!$renew && $data['max_attempts'] < $access->used_attempts) {
                throw ValidationException::withMessages(['max_attempts' => 'Tổng số lượt phải lớn hơn hoặc bằng số lượt đã sử dụng.']);
            }
            $access->update($data);
        });

        return back()->with('success', 'Đã cập nhật quyền thi.');
    }

    public function bulkDestroy(Request $request)
    {
        $this->admin();
        $data = $request->validate(['ids' => 'required|array|min:1|max:1000', 'ids.*' => 'required|integer|distinct']);
        return DB::transaction(function () use ($data) {
            $accesses = ExamAccess::whereIn('id', $data['ids'])
                ->whereHas('exam', fn ($query) => $query->where('exam_track', ExamTrack::current()))
                ->whereHas('user', fn ($query) => $query->where('exam_track', ExamTrack::current()))
                ->orderBy('id')->lockForUpdate()->get();
            abort_unless($accesses->count() === count($data['ids']), 404);
            foreach ($accesses as $access) {
                if ($access->attempts()->exists()) {
                    throw ValidationException::withMessages(['delete' => 'Chưa xóa quyền thi nào. Danh sách có quyền đã phát sinh bài làm. Hãy bỏ chọn quyền đó hoặc thu hồi quyền để giữ lịch sử.']);
                }
            }
            foreach ($accesses as $access) $access->delete();
            return back()->with('success', 'Đã xóa '.$accesses->count().' quyền thi chưa sử dụng.');
        });
    }

    public function destroy(ExamAccess $examAccess)
    {
        $this->admin();
        if ($examAccess->attempts()->exists()) {
            return back()->withErrors(['delete' => 'Quyền đã phát sinh lượt thi. Hãy thu hồi quyền thay vì xóa.']);
        }
        $examAccess->delete();

        return back()->with('success', 'Đã xóa quyền thi chưa sử dụng.');
    }
}
