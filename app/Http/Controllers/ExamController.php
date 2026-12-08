<?php

namespace App\Http\Controllers;

use App\Models\Exam;
use App\Models\ExamAccess;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Support\ExamTrack;
use App\Support\ExamMedia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ExamController extends Controller
{
    private function owner(Exam $exam): void
    {
        abort_unless(auth()->user()->role === 'admin' || $exam->created_by === auth()->id(), 403);
    }

    public function index()
    {
        return Inertia::render('Exams', ['exams' => Exam::where('exam_track', ExamTrack::current())->withCount('questions')->with('questions:questions.id,content,part,kind,skill')->latest()->paginate(15), 'questions' => Question::where('exam_track', ExamTrack::current())->get(['id', 'part', 'content', 'subject_id', 'kind', 'skill']), 'subjects' => ExamTrack::current() === 'course' ? Subject::where('is_active', true)->orderBy('name')->get() : []]);
    }

    private function data(Request $r): array
    {
        $data = $r->validate(['title' => 'required|string|max:255', 'description' => 'nullable|string|max:10000', 'duration_minutes' => 'required|integer|between:5,360', 'shuffle_reading' => 'sometimes|boolean', 'subject_id' => [ExamTrack::current() === 'course' ? 'required' : 'nullable', Rule::exists('subjects', 'id')->where('is_active', true)]]);
        if (ExamTrack::current() !== 'toeic') {
            $data['shuffle_reading'] = false;
        }
        if (ExamTrack::current() !== 'course') {
            $data['subject_id'] = null;
        }

return $data;
    }

    public function shuffleReading(Request $request, Exam $exam)
    {
        $this->owner($exam);
        abort_unless($exam->exam_track === 'toeic', 422);
        $data = $request->validate(['shuffle_reading' => 'required|boolean']);
        $exam->update($data);

        return back()->with('success', 'Đã cập nhật trộn Reading cho các lượt thi bắt đầu sau này.');
    }

    public function store(Request $r)
    {
        Exam::create($this->data($r) + ['created_by' => auth()->id(), 'exam_track' => ExamTrack::current(), 'status' => 'draft']);

        return back()->with('success', 'Đã tạo đề nháp.');
    }

    private function previewQuestions(Exam $exam, ?string $part)
    {
        return $exam->questions()->with('group:id,passage,media_path')
            ->when($part !== null, fn ($query) => $exam->exam_track === 'toeic'
                ? $query->where('questions.part', (int) $part)
                : ($part === 'general' ? $query->whereNull('skill') : $query->where('skill', $part)))
            ->get()->map(fn ($question) => $question->only(['id', 'part', 'skill', 'kind', 'content', 'options', 'correct_option', 'explanation', 'question_group_id']) + [
                'passage' => $question->group?->passage, 'media_path' => $question->group?->media_path,
                'display_media_path' => ExamMedia::displayPath($question->group?->media_path),
            ]);
    }

    public function preview(Request $request, Exam $exam)
    {
        $this->owner($exam);
        $index = $exam->questions()->get(['questions.id', 'part', 'skill'])->map->only(['id', 'part', 'skill']);
        $available = $exam->exam_track === 'toeic' ? array_map('strval', range(1, 7)) : ['listening', 'reading', 'writing', 'speaking', 'general'];
        $request->validate(['part' => ['nullable', Rule::in($available)]]);
        $part = (string) ($request->input('part') ?? ($exam->exam_track === 'toeic' ? ($index->first()['part'] ?? 1) : ($index->first()['skill'] ?? 'general')));

        return Inertia::render('ExamPreview', [
            'exam' => $exam->only(['id', 'title', 'status', 'duration_minutes']),
            'question_index' => $index, 'active_part' => $part,
            'questions' => $this->previewQuestions($exam, $part),
        ]);
    }

    public function previewPart(Exam $exam, string $part)
    {
        $this->owner($exam);
        abort_unless(in_array($part, $exam->exam_track === 'toeic' ? array_map('strval', range(1, 7)) : ['listening', 'reading', 'writing', 'speaking', 'general'], true), 404);

        return response()->json(['questions' => $this->previewQuestions($exam, $part)]);
    }

    public function preloadPreview(Exam $exam)
    {
        $this->owner($exam);

        return response()->json(['questions' => $this->previewQuestions($exam, null)]);
    }

    public function updateQuestion(Request $request, Exam $exam, Question $question)
    {
        $this->owner($exam);
        $data = $request->validate([
            'content' => 'required|string|max:10000',
            'options' => 'required|array:A,B,C,D',
            'options.A' => ($question->kind === 'mcq' ? 'required' : 'nullable').'|string|max:10000',
            'options.B' => ($question->kind === 'mcq' ? 'required' : 'nullable').'|string|max:10000',
            'options.C' => 'nullable|string|max:10000', 'options.D' => 'nullable|string|max:10000',
            'correct_option' => $question->kind === 'mcq' ? 'required|in:A,B,C,D' : 'nullable|string',
            'explanation' => 'nullable|string|max:20000',
            'passage' => 'nullable|string|max:60000', 'media_path' => 'nullable|string|max:500',
            'media_file' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:8192|dimensions:max_width=8000,max_height=8000',
        ]);
        $data += ['passage' => $question->group?->passage, 'media_path' => $question->group?->media_path];
        if (! filled(strip_tags($data['content']))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['content' => 'Nội dung câu hỏi không được để trống.']);
        }
        if ($question->kind === 'mcq' && ! filled(strip_tags($data['options'][$data['correct_option']] ?? ''))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['correct_option' => 'Đáp án đúng phải có nội dung.']);
        }

        $uploadedPath = null;
        try {
        return DB::transaction(function () use ($request, $exam, $question, $data, &$uploadedPath) {
            $locked = Exam::whereKey($exam->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'draft', 422, 'Đóng đề thi trước khi chỉnh sửa câu hỏi.');
            $attached = $locked->questions()->where('questions.id', $question->id)->firstOrFail();
            if ($request->hasFile('media_file')) {
                $uploadedPath = $request->file('media_file')->store('questions/images', 'public');
                abort_unless($uploadedPath, 500, 'Không thể lưu hình ảnh. Vui lòng thử lại.');
                ExamMedia::optimize($uploadedPath);
                $data['media_path'] = $uploadedPath;
            }
            // Edit a private copy for this exam. Other exams and attempt snapshots retain their content.
            $copy = $attached->replicate();
            $copy->fill(collect($data)->only(['content','options','correct_option','explanation'])->all());
            $copy->created_by = auth()->id();
            $copy->save();
            $locked->questions()->detach($attached->id);
            $locked->questions()->attach($copy->id, ['position' => $attached->pivot->position]);

            if (! $attached->group && filled($data['media_path'])) {
                $group = QuestionGroup::create(['exam_track' => $exam->exam_track, 'part' => $attached->part, 'subject_id' => $attached->subject_id, 'title' => 'Question '.$attached->id.' material', 'passage' => $data['passage'], 'media_path' => $data['media_path'], 'created_by' => auth()->id()]);
                $copy->update(['question_group_id' => $group->id]);
            }

            if ($attached->group && (
                ($data['passage'] ?? '') !== ($attached->group->passage ?? '') ||
                ($data['media_path'] ?? '') !== ($attached->group->media_path ?? '')
            )) {
                $group = $attached->group->replicate();
                $group->fill(['passage' => $data['passage'], 'media_path' => $data['media_path'], 'created_by' => auth()->id()]);
                $group->save();
                foreach ($locked->questions()->where('question_group_id', $attached->question_group_id)->get() as $member) {
                    // All questions in a conversation use the same updated material.
                    if ($member->id === $copy->id) {
                        $member->update(['question_group_id' => $group->id]);
                    } else {
                        $memberCopy = $member->replicate();
                        $memberCopy->fill(['question_group_id' => $group->id, 'created_by' => auth()->id()]);
                        $memberCopy->save();
                        $locked->questions()->detach($member->id);
                        $locked->questions()->attach($memberCopy->id, ['position' => $member->pivot->position]);
                    }
                }
            }

            $part = $exam->exam_track === 'toeic' ? $attached->part : ($attached->skill ?: 'general');
            return redirect(($request->attributes->get('admin_base') ?: '').'/exams/'.$exam->id.'/preview?part='.$part)->with('success', 'Đã lưu câu hỏi trong đề thi.');
        });
        } catch (\Throwable $exception) {
            if ($uploadedPath) Storage::disk('public')->delete([$uploadedPath, ExamMedia::optimizedPath($uploadedPath)]);
            throw $exception;
        }
    }

    public function update(Request $r, Exam $exam)
    {
        $this->owner($exam);
        if ($exam->status !== 'draft' || ExamAccess::where('exam_id', $exam->id)->exists()) {
            return back()->withErrors(['exam' => 'Đề đã mở hoặc được cấp quyền thi. Hãy tạo đề mới để giữ lịch sử.']);
        }$data = $this->data($r);
        if ($exam->questions()->exists() && $exam->subject_id !== ($data['subject_id'] ? (int) $data['subject_id'] : null)) {
            return back()->withErrors(['subject_id' => 'Không thể đổi môn khi đề đã có câu hỏi.']);
        }$exam->update($data);

        return back()->with('success', 'Đã cập nhật đề thi.');
    }

    public function attach(Request $r, Exam $exam)
    {
        $this->owner($exam);
        $v = $r->validate(['question_id' => ['required', Rule::exists('questions', 'id')->where('exam_track', ExamTrack::current())]]);

        return DB::transaction(function () use ($exam, $v) {
            $exam = Exam::whereKey($exam->id)->lockForUpdate()->firstOrFail();
            if ($exam->status !== 'draft') {
                return back()->withErrors(['exam' => 'Đóng đề trước khi thay đổi câu hỏi.']);
            }$q = Question::findOrFail($v['question_id']);
            if ($q->subject_id !== $exam->subject_id) {
                return back()->withErrors(['question_id' => 'Câu hỏi phải cùng môn với đề thi.']);
            }if ($exam->questions()->where('questions.id', $q->id)->exists()) {
                return back()->withErrors(['question_id' => 'Câu hỏi đã có trong đề.']);
            }$exam->questions()->attach($q->id, ['position' => ((int) $exam->questions()->max('exam_questions.position')) + 1]);

            return back()->with('success', 'Đã thêm câu hỏi vào đề.');
        });
    }

    public function detach(Exam $exam, Question $question)
    {
        $this->owner($exam);
        if ($exam->status !== 'draft') {
            return back()->withErrors(['exam' => 'Đóng đề trước khi gỡ câu hỏi.']);
        }$exam->questions()->detach($question->id);

        return back()->with('success', 'Đã gỡ câu hỏi khỏi đề.');
    }

    public function status(Request $r, Exam $exam)
    {
        $this->owner($exam);
        $data = $r->validate(['status' => 'required|in:draft,published']);
        if ($data['status'] === 'published' && ! $exam->questions()->exists()) {
            return back()->withErrors(['status' => 'Cần thêm câu hỏi trước khi mở đề.']);
        }$exam->update($data);

        return back()->with('success', $data['status'] === 'published' ? 'Đã mở đề thi.' : 'Đã đóng đề thi.');
    }

    public function destroy(Exam $exam)
    {
        $this->owner($exam);
        if (ExamAccess::where('exam_id', $exam->id)->exists() || \App\Models\ExamRound::where('exam_id', $exam->id)->exists() || $exam->status === 'published') {
            return back()->withErrors(['delete' => 'Đề đã mở hoặc có quyền thi, không thể xóa. Hãy đóng đề để ngừng sử dụng.']);
        }$exam->questions()->detach();
        $exam->delete();

        return back()->with('success','Đã xóa đề nháp.');
    }
}
