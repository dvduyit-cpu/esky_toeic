<?php

namespace App\Http\Controllers;

use App\Models\Exam;
use App\Models\ExamAccess;
use App\Models\ExamRound;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\User;
use App\Support\ExamTrack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class UserController extends Controller
{
    public function importTemplate()
    {
        $this->admin();
        return \App\Support\ExcelFiles::download('mau-tai-khoan-'.ExamTrack::current().'.xlsx', ['STT', 'Họ tên', 'Ngày sinh', 'Tháng sinh', 'Năm sinh', 'CCCD', 'Điện thoại', 'Email', 'Ngày thi', 'Ca thi', 'ten_dang_nhap', 'mat_khau'], []);
    }

    public function import(Request $request)
    {
        $this->admin();
        $request->validate(['file' => 'required|file|mimes:xlsx|max:5120', 'preview' => 'sometimes|boolean']);
        $round = $this->roundSelection($request, true);
        $rows = \App\Support\StudentExcelImport::read($request->file('file')->getRealPath(), ExamTrack::current());
        $normalizeSession = static function ($value): string {
            $value = \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii((string) $value));
            $value = trim(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $value)));
            return preg_replace('/^ca\s+/', '', $value);
        };
        foreach ($rows as $row) {
            if (filled($row['exam_date'] ?? null) || filled($row['session_label'] ?? null)) {
                if (!$round) throw ValidationException::withMessages(['file' => 'Dòng '.$row['row'].': file có ngày/ca thi. Hãy chọn khóa thi tương ứng hoặc để trống hai cột Ngày thi và Ca thi.']);
                if (filled($row['exam_date']) && $row['exam_date'] !== $round->exam_date->toDateString()) throw ValidationException::withMessages(['file' => 'Dòng '.$row['row'].': ngày thi trong Excel là '.$row['exam_date'].', nhưng khóa “'.$round->name.'” thi ngày '.$round->exam_date->format('d/m/Y').'. Chọn đúng khóa hoặc sửa ngày trong file.']);
                $session = $round->access_mode === 'session' ? $round->session_name : 'Cả ngày';
                if (filled($row['session_label']) && $normalizeSession($row['session_label']) !== $normalizeSession($session)) throw ValidationException::withMessages(['file' => 'Dòng '.$row['row'].': ca thi trong Excel là “'.$row['session_label'].'”, nhưng khóa “'.$round->name.'” có ca “'.$session.'”. Chọn đúng khóa hoặc sửa ca trong file.']);
            }
        }
        if ($request->boolean('preview')) {
            return response()->json(['count' => count($rows), 'rows' => array_map(fn ($row) => collect($row)->except(['password', 'email'])->all() + ['username' => $row['email']], array_slice($rows, 0, 20))]);
        }
        try { DB::transaction(function () use ($rows, $round) {
            foreach ($rows as $row) {
                $user = User::create(collect($row)->only(array_values(\App\Support\CandidateDetails::COLUMNS))->all() + ['name' => $row['name'], 'email' => $row['email'], 'password' => $row['password'], 'role' => 'student', 'is_active' => true, 'exam_track' => ExamTrack::current(), 'login_scope' => ExamTrack::current()]);
                if ($round) $this->assignRound($user, $round);
            }
        }); }
        catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['file' => 'Có tên đăng nhập vừa được tạo bởi yêu cầu khác. Hãy kiểm tra lại file trước khi nhập.']);
        }
        return back()->with('success', 'Đã nhập '.count($rows).' tài khoản'.($round ? ' và xếp vào khóa '.$round->name : '').'.');
    }

    private function admin(): void
    {
        abort_unless(auth()->user()->role === 'admin', 403);
    }

    private function managed(): bool
    {
        return request()->is('manage/*');
    }

    public function index(Request $r)
    {
        $this->admin();
        $filters = $r->validate(['search' => 'nullable|string|max:255', 'type' => 'nullable|in:staff,student']);
        $type = $this->managed() ? 'student' : ($filters['type'] ?? 'staff');

        return Inertia::render('Users', ['users' => User::with(['examAccesses' => fn ($q) => $q->with(['round:id,name', 'exam:id,status'])->withCount('attempts')->withCount(['attempts as live_attempts_count' => fn ($a) => $a->whereNull('submitted_at')->where('expires_at', '>', now())])])->whereIn('role', $type === 'student' ? ['student'] : ['admin', 'teacher'])->when($type === 'student', fn ($q) => $q->where('exam_track', ExamTrack::current()))->when($filters['search'] ?? null, fn ($q, $v) => $q->where(fn ($s) => $s->where('name', 'like', '%'.$v.'%')->orWhere('email', 'like', '%'.$v.'%')))->latest()->paginate(15)->withQueryString()->through(function ($user) {
            foreach ($user->examAccesses as $access) {
                $access->setAttribute('archived', !$access->is_active || $access->exam->status !== 'published' || now()->gte($access->closesAt()) || (!$access->live_attempts_count && $access->used_attempts >= $access->max_attempts));
            }
            return $user;
        }), 'search' => $filters['search'] ?? '',  'type' => $type,
 'exam_rounds' => $type === 'student' ? ExamRound::where('exam_track', ExamTrack::current())->whereDate('exam_date', '>=', now('Asia/Bangkok')->toDateString())->whereHas('exam', fn ($q) => $q->where('status', 'published')->has('questions'))->with('exam:id,title')->orderByDesc('exam_date')->get()->filter(fn ($round) => now()->lt((new ExamAccess($round->only(['exam_date', 'access_mode', 'start_time', 'end_time'])))->closesAt()))->values() : [],
 'exams' => $type === 'student' ? Exam::where('exam_track', ExamTrack::current())->where('status', 'published')->has('questions')->withCount('questions')->orderBy('title')->get(['id', 'title']) : [],
 'today' => now('Asia/Bangkok')->toDateString(),
 'all_exam_rounds' => $type === 'student' ? ExamRound::where('exam_track', ExamTrack::current())->with('exam:id,title,status')->withCount('accesses')->orderByDesc('id')->get()->map(function ($round) {
     $expired = now()->gte((new ExamAccess($round->only(['exam_date', 'access_mode', 'start_time', 'end_time'])))->closesAt());
     $round->setAttribute('availability', $expired ? 'expired' : ($round->exam->status !== 'published' ? 'closed' : (!$round->exam->questions()->exists() ? 'empty' : 'available')));
     return $round;
 }) : [],
 ]);
    }

    public function store(Request $r)
    {
        $this->admin();
        $scope = $r->input('role') === 'student' ? ExamTrack::current() : 'staff';
        $student = $r->input('role') === 'student';
        if ($student && !filled($r->input('password'))) $r->merge(['password' => '123456']);
        $data = $r->validate(['name' => 'required|string|max:255', 'email' => ['required', 'string', $student ? 'regex:/^[a-zA-Z0-9_.@+\-]+$/' : 'email', 'max:255', Rule::unique('users')->where('login_scope', $scope)], 'password' => 'required|string|min:'.($student ? 4 : 12).'|max:128', 'role' => ['required', Rule::in($this->managed() ? ['student'] : ['admin', 'teacher', 'student'])], 'managed_tracks' => 'sometimes|array', 'managed_tracks.*' => ['string', Rule::in(array_keys(ExamTrack::all()))]]);
        if ($student) { $details = $r->validate(\App\Support\CandidateDetails::rules()); \App\Support\CandidateDetails::validateDate($details); $data += $details; }
        $data['managed_tracks'] = $data['role'] === 'teacher' ? ($data['managed_tracks'] ?? ['toeic']) : null;
        $round = $this->roundSelection($r, $student);
        $r->validate(['grant_now' => ['sometimes', 'boolean']]);
        $grant = $student && $r->boolean('grant_now') ? $r->validate(\App\Support\ExamGrant::rules()) : null;
        if ($grant && $round) {
            throw ValidationException::withMessages(['exam_round_id' => 'Chọn khóa thi hoặc cấp ngày/ca trực tiếp.']);
        }
        if ($grant && $grant['access_mode'] === 'session') {
            $grant['start_time'] .= ':00';
            $grant['end_time'] .= ':00';
        }
        DB::transaction(function () use ($data, $scope, $round, $grant) {
            $user = User::create($data + ['is_active' => true, 'exam_track' => ExamTrack::current(), 'login_scope' => $scope]);
            if ($round) $this->assignRound($user, $round);
            if ($grant) ExamAccess::create($grant + ['user_id' => $user->id, 'created_by' => auth()->id()]);
        });

        return back()->with('success', $round ? 'Đã tạo tài khoản và cấp toàn bộ đề của đợt thi.' : 'Đã tạo tài khoản.');
    }

    public function update(Request $r, User $user)
    {
        $this->admin();
        $data = $r->validate(['name' => 'required|string|max:255', 'role' => ['required', Rule::in($this->managed() ? ['student'] : ['admin', 'teacher', 'student'])], 'is_active' => 'required|boolean', 'password' => 'nullable|string|min:'.($user->role === 'student' ? 4 : 12).'|max:128', 'managed_tracks' => 'sometimes|array', 'managed_tracks.*' => ['string', Rule::in(array_keys(ExamTrack::all()))]]);
        if ($user->role === 'student') { $details = $r->validate(\App\Support\CandidateDetails::rules()); \App\Support\CandidateDetails::validateDate($details); $data += $details; }
        if ($user->id === auth()->id() && ($data['role'] !== 'admin' || ! $data['is_active'])) {
            return back()->withErrors(['role' => 'Không thể tự hạ quyền hoặc khóa chính mình.']);
        }if (($user->role === 'student') !== ($data['role'] === 'student')) {
            return back()->withErrors(['role' => 'Tài khoản thi và quản trị được tạo riêng.']);
        }if (empty($data['password'])) {
            unset($data['password']);
        }if ($data['role'] !== 'teacher') {
            $data['managed_tracks'] = null;
        }
        $round = $this->roundSelection($r, $user->role === 'student');
        DB::transaction(function () use ($user, $data, $round) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $user->update($data);
            if ($round) $this->assignRound($user, $round);
        });

        return back()->with('success', 'Đã cập nhật tài khoản.');
    }

    public function bulkLock(Request $request)
    {
        $this->admin();
        $data = $request->validate(['ids' => 'required|array|min:1|max:1000', 'ids.*' => 'required|integer|distinct', 'type' => 'required|in:student,staff']);
        $student = $this->managed() || $data['type'] === 'student';
        return DB::transaction(function () use ($data, $student) {
            $users = User::whereIn('id', $data['ids'])->whereIn('role', $student ? ['student'] : ['admin', 'teacher'])
                ->when($student, fn ($query) => $query->where('exam_track', ExamTrack::current()))->orderBy('id')->lockForUpdate()->get();
            abort_unless($users->count() === count($data['ids']), 404);
            if ($users->contains('id', auth()->id())) {
                throw ValidationException::withMessages(['lock' => 'Chưa khóa tài khoản nào. Hãy bỏ chọn tài khoản đang đăng nhập.']);
            }
            foreach ($users as $user) $user->update(['is_active' => false]);
            return back()->with('success', 'Đã khóa '.$users->count().' tài khoản. Lịch sử thi được giữ nguyên.');
        });
    }

    public function bulkDestroy(Request $request)
    {
        $this->admin();
        $data = $request->validate(['ids' => 'required|array|min:1|max:1000', 'ids.*' => 'required|integer|distinct', 'type' => 'required|in:student,staff', 'delete_history' => 'sometimes|boolean']);
        $student = $this->managed() || $data['type'] === 'student';
        return DB::transaction(function () use ($data, $student) {
            $users = User::whereIn('id', $data['ids'])->whereIn('role', $student ? ['student'] : ['admin', 'teacher'])
                ->when($student, fn ($query) => $query->where('exam_track', ExamTrack::current()))->orderBy('id')->lockForUpdate()->get();
            abort_unless($users->count() === count($data['ids']), 404);
            foreach ($users as $user) {
                $deleteHistory = $user->role === 'student' && ($data['delete_history'] ?? false);
                if ($user->id === auth()->id() || ($deleteHistory ? $this->hasCreatedData($user) : $this->hasHistory($user))) {
                    throw ValidationException::withMessages(['delete' => 'Chưa xóa tài khoản nào. Danh sách có tài khoản đang đăng nhập hoặc đã có dữ liệu. Hãy bỏ chọn các tài khoản đó; có thể khóa để giữ lịch sử.']);
                }
            }
            foreach ($users as $user) {
                if ($user->role === 'student' && ($data['delete_history'] ?? false)) {
                    $accesses = ExamAccess::where('user_id', $user->id)->orderBy('id')->lockForUpdate()->get();
                    $recordings = [];
                    foreach ($accesses as $access) {
                        foreach ($access->attempts()->lockForUpdate()->get() as $attempt) {
                            foreach ($attempt->recordings ?? [] as $path) {
                                if (is_string($path) && preg_match('~\Aexam-recordings/[a-zA-Z0-9_-]+\.[a-zA-Z0-9]+\z~', $path)) $recordings[] = $path;
                            }
                            $attempt->delete();
                        }
                        $access->delete();
                    }
                    DB::afterCommit(function () use ($recordings) {
                        if ($recordings) \Illuminate\Support\Facades\Storage::disk('local')->delete($recordings);
                    });
                }
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $user->delete();
            }
            return back()->with('success', 'Đã xóa '.$users->count().' tài khoản'.(($data['delete_history'] ?? false) ? ' cùng quyền thi và bài làm.' : ' chưa sử dụng.'));
        });
    }

    private function hasCreatedData(User $user): bool
    {
        return ExamAccess::where('created_by', $user->id)->where('user_id', '!=', $user->id)->exists() || ExamRound::where('created_by', $user->id)->exists() || Exam::where('created_by', $user->id)->exists() || Question::where('created_by', $user->id)->exists() || QuestionGroup::where('created_by', $user->id)->exists();
    }

    private function hasHistory(User $user): bool
    {
        return ExamAccess::where('user_id', $user->id)->orWhere('created_by', $user->id)->exists() || ExamRound::where('created_by', $user->id)->exists() || Exam::where('created_by', $user->id)->exists() || Question::where('created_by', $user->id)->exists() || QuestionGroup::where('created_by', $user->id)->exists();
    }

    public function destroy(Request $request, User $user)
    {
        $this->admin();
        if ($user->role === 'student' && $request->boolean('delete_history')) {
            $request->merge(['ids' => [$user->id], 'type' => 'student']);
            return $this->bulkDestroy($request);
        }
        if ($user->id === auth()->id()) {
            return back()->withErrors(['delete' => 'Không thể xóa tài khoản đang đăng nhập.']);
        }if ($this->hasHistory($user)) {
            return back()->withErrors(['delete' => 'Tài khoản đã có dữ liệu. Hãy khóa tài khoản để giữ lịch sử.']);
        }$user->delete();

        return back()->with('success','Đã xóa tài khoản chưa sử dụng.');
    }

    public function storeRound(Request $request)
    {
        $this->admin();
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'exam_id' => ['required', Rule::exists('exams', 'id')->where('exam_track', ExamTrack::current())->where('status', 'published')],
            'exam_date' => 'required|date_format:Y-m-d|after_or_equal:'.now('Asia/Bangkok')->toDateString(),
            'access_mode' => 'required|in:day,session', 'max_attempts' => 'required|integer|between:1,100',
            'session_name' => 'exclude_unless:access_mode,session|required|string|max:255',
            'start_time' => 'exclude_unless:access_mode,session|required|date_format:H:i',
            'end_time' => 'exclude_unless:access_mode,session|required|date_format:H:i|after:start_time',
        ]);
        if (!Exam::findOrFail($data['exam_id'])->questions()->exists()) {
            throw ValidationException::withMessages(['exam_id' => 'Đề thi chưa có câu hỏi.']);
        }
        if (now()->gte((new ExamAccess($data))->closesAt())) {
            throw ValidationException::withMessages(['end_time' => 'Ca thi đã kết thúc. Hãy chọn giờ kết thúc hoặc ngày thi trong tương lai.']);
        }
        ExamRound::create($data + ['exam_track' => ExamTrack::current(), 'created_by' => auth()->id()]);
        return back()->with('success', 'Đã tạo đợt thi. Chọn đợt khi tạo tài khoản để cấp trọn đề.');
    }

    public function roundStudents(Request $request, ExamRound $examRound)
    {
        $this->admin();
        abort_unless($examRound->exam_track === ExamTrack::current(), 404);
        $data = $request->validate(['search' => 'nullable|string|max:255']);
        $students = $examRound->accesses()->whereHas('user', fn ($query) => $query->where('role', 'student')->where('exam_track', ExamTrack::current()))
            ->when($data['search'] ?? null, fn ($query, $search) => $query->whereHas('user', fn ($user) => $user->where(fn ($names) => $names->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'))))
            ->with('user:id,name,email,student_number,birth_day,birth_month,birth_year,national_id,phone,contact_email,is_active')
            ->withCount('attempts')->orderBy('id')->paginate(50);
        return response()->json($students);
    }

    public function updateRound(Request $request, ExamRound $examRound)
    {
        $this->admin();
        abort_unless($examRound->exam_track === ExamTrack::current(), 404);
        return DB::transaction(function () use ($request, $examRound) {
            $round = ExamRound::whereKey($examRound->id)->lockForUpdate()->firstOrFail();
            $data = $request->validate(['name' => 'required|string|max:255']);
            if ($request->has('exam_id')) {
                $data += $request->validate([
                    'exam_id' => ['required', Rule::exists('exams', 'id')->where('exam_track', ExamTrack::current())->where('status', 'published')],
                    'exam_date' => 'required|date_format:Y-m-d|after_or_equal:'.now('Asia/Bangkok')->toDateString(),
                    'access_mode' => 'required|in:day,session', 'max_attempts' => 'required|integer|between:1,100',
                    'session_name' => 'exclude_unless:access_mode,session|required|string|max:255',
                    'start_time' => 'exclude_unless:access_mode,session|required|date_format:H:i',
                    'end_time' => 'exclude_unless:access_mode,session|required|date_format:H:i|after:start_time',
                ]);
                if (!Exam::findOrFail($data['exam_id'])->questions()->exists()) throw ValidationException::withMessages(['exam_id' => 'Đề thi chưa có câu hỏi.']);
                if (now()->gte((new ExamAccess($data))->closesAt())) throw ValidationException::withMessages(['end_time' => 'Ca thi đã kết thúc. Hãy chọn ngày hoặc giờ trong tương lai.']);
                if ($data['access_mode'] === 'day') $data += ['session_name' => null, 'start_time' => null, 'end_time' => null];
                $accesses = $round->accesses()->orderBy('id')->lockForUpdate()->get();
                foreach ($accesses as $access) {
                    if ($data['max_attempts'] < $access->used_attempts) {
                        throw ValidationException::withMessages(['max_attempts' => 'Số lượt thi phải lớn hơn hoặc bằng số lượt đã sử dụng của mọi tài khoản trong khóa.']);
                    }
                    if (ExamAccess::where('user_id', $access->user_id)->whereKeyNot($access->id)
                        ->where('exam_id', $data['exam_id'])->whereDate('exam_date', $data['exam_date'])
                        ->where('access_mode', $data['access_mode'])
                        ->when($data['access_mode'] === 'session', fn ($query) => $query->where('start_time', $data['start_time'].':00'))->exists()) {
                        throw ValidationException::withMessages(['exam_date' => 'Có tài khoản đã được cấp đề này vào ngày hoặc ca đã chọn.']);
                    }
                }
                $schedule = $data;
                unset($schedule['name']);
                foreach ($accesses as $access) $access->update($schedule);
            } elseif (!$round->accesses()->exists() || count($request->except(['name', '_token', '_method'])) > 0) {
                throw ValidationException::withMessages(['exam_id' => 'Vui lòng chọn đề thi và điền đầy đủ lịch thi.']);
            }
            $round->update($data);
            return back()->with('success', 'Đã cập nhật khóa thi.');
        });
    }

    public function destroyRound(ExamRound $examRound)
    {
        $this->admin();
        abort_unless($examRound->exam_track === ExamTrack::current(), 404);
        return DB::transaction(function () use ($examRound) {
            $round = ExamRound::whereKey($examRound->id)->lockForUpdate()->firstOrFail();
            if ($round->accesses()->exists()) throw ValidationException::withMessages(['delete' => 'Khóa đã xếp tài khoản. Hãy xử lý các quyền thi của khóa trước khi xóa.']);
            $round->delete();
            return back()->with('success', 'Đã xóa khóa thi.');
        });
    }

    private function roundSelection(Request $request, bool $student): ?ExamRound
    {
        $data = $request->validate(['exam_round_id' => ['nullable', Rule::prohibitedIf(!$student), Rule::exists('exam_rounds', 'id')->where('exam_track', ExamTrack::current())]]);
        return empty($data['exam_round_id']) ? null : ExamRound::findOrFail($data['exam_round_id']);
    }

    private function assignRound(User $user, ExamRound $round): void
    {
        $round = ExamRound::whereKey($round->id)->lockForUpdate()->firstOrFail();
        $exam = Exam::whereKey($round->exam_id)->lockForUpdate()->firstOrFail();
        $values = $round->only(['exam_id', 'exam_date', 'access_mode', 'session_name', 'start_time', 'end_time', 'max_attempts']);
        $access = new ExamAccess($values);
        if ($exam->status !== 'published' || !$exam->questions()->exists() || now()->gte($access->closesAt())) {
            throw ValidationException::withMessages(['exam_round_id' => 'Đợt thi đã hết hạn hoặc đề thi chưa mở.']);
        }
        $existing = ExamAccess::where('user_id', $user->id)->where('exam_id', $round->exam_id)->whereDate('exam_date', $round->exam_date)
            ->where('access_mode', $round->access_mode)->when($round->access_mode === 'session', fn ($q) => $q->where('start_time', $round->start_time))->first();
        if ($existing) {
            $existing->update(['exam_round_id' => $round->id]);
            return;
        }
        ExamAccess::create($values + ['user_id' => $user->id, 'exam_round_id' => $round->id, 'is_active' => true, 'created_by' => auth()->id()]);
    }
}
