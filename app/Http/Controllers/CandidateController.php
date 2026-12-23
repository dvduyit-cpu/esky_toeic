<?php

namespace App\Http\Controllers;

use App\Models\ExamAccess;
use App\Models\ExamAttempt;
use App\Support\ExamTrack;
use App\Support\ExamMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CandidateController extends Controller
{
    public function index(): Response
    {
        $accesses = ExamAccess::where('user_id', auth()->id())->whereHas('exam', fn ($q) => $q->where('exam_track', auth()->user()->exam_track))->with(['exam:id,title,description,duration_minutes,status', 'round:id,name'])->withCount('attempts')->latest('exam_date')->get();
        $attempts = ExamAttempt::whereNull('merge_sources')->whereIn('exam_access_id', $accesses->pluck('id'))->latest()->get(['id', 'exam_access_id', 'attempt_number', 'started_at', 'expires_at', 'submitted_at', 'graded_at']);
        foreach ($attempts as $attempt) {
            if (! $attempt->submitted_at && ! $attempt->expires_at->isFuture()) {
                DB::transaction(function () use ($attempt) {
                    ExamAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail()->finish();
                });
                $attempt->refresh();
            }
        }

        return Inertia::render('Candidate/Home', [
            'candidate' => auth()->user()->only(['name', 'student_number', 'birth_day', 'birth_month', 'birth_year', 'national_id', 'phone', 'contact_email']),
            'accesses' => $accesses->map(fn ($access) => $access->toArray() + ['opens_at' => $access->opensAt()->toIso8601String(), 'closes_at' => $access->closesAt()->toIso8601String()]),
            'attempts' => $attempts->map(fn ($attempt) => $attempt->only(['id', 'exam_access_id', 'attempt_number', 'started_at', 'expires_at', 'submitted_at', 'graded_at'])),
            'today' => now('Asia/Bangkok')->toDateString(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function start(ExamAccess $examAccess): RedirectResponse
    {
        abort_unless($examAccess->user_id === auth()->id(), 403);
        $attempt = DB::transaction(function () use ($examAccess) {
            $access = ExamAccess::whereKey($examAccess->id)->lockForUpdate()->firstOrFail();
            $this->assertAvailable($access);
            $current = $access->attempts()->whereNull('submitted_at')->latest()->lockForUpdate()->first();
            if ($current && $current->expires_at->isFuture()) {
                return $current;
            }
            if ($current) {
                $current->finish();
            }
            if ($access->remaining_attempts <= 0) {
                throw ValidationException::withMessages(['access' => 'You have used all assigned attempts.']);
            }
            $questions = $access->exam->questions()->with('group')->get();
            if ($questions->isEmpty()) {
                throw ValidationException::withMessages(['access' => 'This exam has no questions. Please contact your administrator.']);
            }
            if ($access->exam->exam_track === 'toeic' && $access->exam->shuffle_reading) {
                $questions = \App\Support\ReadingQuestionOrder::shuffle($questions);
            }
            return $access->attempts()->create([
                'attempt_number' => $access->attempts()->count() + 1,
                'questions_snapshot' => $questions->map(fn ($question) => [
                    'id' => $question->id, 'part' => $question->part, 'content' => $question->content,
                    'kind' => $question->kind, 'skill' => $question->skill, 'max_points' => (float) $question->max_points, 'options' => $question->options, 'correct_option' => $question->correct_option,
                    'question_group_id' => $question->question_group_id, 'passage' => $question->group?->passage, 'media_path' => $question->group?->media_path,
                ])->all(),
                // Preparing content reserves this snapshot, but does not start the exam clock.
                'answers' => [], 'started_at' => null, 'expires_at' => $access->closesAt()->utc(),
                'duration_minutes' => $access->exam->duration_minutes,
            ]);
        });

        return redirect(ExamTrack::candidateBase().'/attempts/'.$attempt->id);
    }

    public function enter(ExamAttempt $examAttempt): JsonResponse
    {
        $this->authorizeAttempt($examAttempt);
        $attempt = DB::transaction(function () use ($examAttempt) {
            $attempt = ExamAttempt::whereKey($examAttempt->id)->lockForUpdate()->firstOrFail();
            abort_if($attempt->submitted_at || ! $attempt->expires_at->isFuture(), 409, 'This attempt has ended.');
            if (! $attempt->started_at) {
                $this->assertAvailable($attempt->access);
                $started = now();
                $expires = $started->copy()->addMinutes($attempt->duration_minutes ?? $attempt->access->exam->duration_minutes);
                $close = $attempt->access->closesAt()->utc();
                $attempt->update(['started_at' => $started, 'expires_at' => $expires->min($close)]);
            }

            return $attempt;
        });

        return response()->json([
            'started_at' => $attempt->started_at->toIso8601String(),
            'expires_at' => $attempt->expires_at->toIso8601String(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function show(ExamAttempt $examAttempt): Response
    {
        $this->authorizeAttempt($examAttempt);
        if (! $examAttempt->submitted_at && ! $examAttempt->expires_at->isFuture()) {
            DB::transaction(fn () => ExamAttempt::whereKey($examAttempt->id)->lockForUpdate()->firstOrFail()->finish());
            $examAttempt->refresh();
        }

        return Inertia::render('Candidate/Attempt', [
            'attempt' => $examAttempt->only(['id', 'attempt_number', 'answers', 'started_at', 'expires_at', 'submitted_at', 'graded_at']),
            'retake' => fn () => $examAttempt->submitted_at ? $this->retakeStatus($examAttempt->access) : null,
            'exam' => ['title' => $examAttempt->access->exam->title, 'duration_minutes' => $examAttempt->duration_minutes ?? $examAttempt->access->exam->duration_minutes],
            'questions' => collect($examAttempt->questions_snapshot)->map(fn ($question) => collect($question)->except('correct_option')->all() + ['display_media_path' => ExamMedia::displayPath($question['media_path'] ?? null)]),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    private function retakeStatus(ExamAccess $access): array
    {
        $access->loadCount('attempts');
        $used = $access->used_attempts;
        $remaining = $access->remaining_attempts;
        $active = $access->attempts()->whereNull('submitted_at')->where('expires_at', '>', now())->latest('id')->value('id');
        $available = $access->is_active && $access->exam->status === 'published'
            && now()->gte($access->opensAt()) && now()->lt($access->closesAt());

        return [
            'access_id' => $access->id, 'used_attempts' => $used,
            'max_attempts' => $access->max_attempts, 'remaining_attempts' => $remaining,
            'active_attempt_id' => $active, 'is_available' => $available,
            'can_start' => $available && $remaining > 0 && !$active,
        ];
    }

    public function save(Request $request, ExamAttempt $examAttempt): JsonResponse
    {
        $this->authorizeAttempt($examAttempt);
        DB::transaction(function () use ($request, $examAttempt) {
            $attempt = ExamAttempt::whereKey($examAttempt->id)->lockForUpdate()->firstOrFail();
            abort_if($attempt->submitted_at || ! $attempt->expires_at->isFuture(), 409, 'This attempt has ended.');
            abort_unless($attempt->started_at, 409, 'Enter the exam before saving answers.');
            $request->validate(['partial' => 'sometimes|boolean']);
            $answers = $this->validatedAnswers($request, $attempt);
            $attempt->update(['answers' => $request->boolean('partial') ? array_replace($attempt->answers ?? [], $answers) : $answers]);
        });

        return response()->json(['saved' => true]);
    }

    public function submit(Request $request, ExamAttempt $examAttempt): RedirectResponse
    {
        $this->authorizeAttempt($examAttempt);
        DB::transaction(function () use ($request, $examAttempt) {
            $attempt = ExamAttempt::whereKey($examAttempt->id)->lockForUpdate()->firstOrFail();
            if ($attempt->submitted_at) {
                return;
            }
            if ($attempt->started_at && $attempt->expires_at->isFuture()) {
                $attempt->update(['answers' => $this->validatedAnswers($request, $attempt)]);
            }
            $attempt->finish();
        });

        return redirect(ExamTrack::candidateBase().'/attempts/'.$examAttempt->id);
    }

    private function assertAvailable(ExamAccess $access): void
    {
        if (! $access->is_active || $access->exam->status !== 'published' || now()->lt($access->opensAt()) || now()->gte($access->closesAt())) {
            throw ValidationException::withMessages(['access' => 'This exam is outside its scheduled window, unavailable or access has been revoked. Times use UTC+7.']);
        }
    }

    private function authorizeAttempt(ExamAttempt $attempt): void
    {
        abort_if($attempt->merge_sources !== null, 404);
        abort_unless($attempt->access->user_id === auth()->id(), 403);
        if (! $attempt->submitted_at) {
            abort_unless($attempt->access->is_active && $attempt->access->exam->status === 'published', 403, 'Exam access has been suspended.');
        }
    }

    private function validatedAnswers(Request $request, ExamAttempt $attempt): array
    {
        $data = $request->validate(['answers' => 'present|array', 'answers.*' => 'nullable|string|max:20000']);
        $questions = collect($attempt->questions_snapshot)->keyBy('id');
        foreach ($data['answers'] as $id => $answer) {
            $question = $questions->get($id);
            if (! $question) {
                throw ValidationException::withMessages(['answers' => 'This question does not belong to this attempt.']);
            }
            $kind = $question['kind'] ?? 'mcq';
            if ($kind === 'mcq' && $answer !== null && (! in_array($answer, ['A', 'B', 'C', 'D'], true) || ! filled($question['options'][$answer] ?? null))) {
                throw ValidationException::withMessages(['answers' => 'Invalid multiple-choice answer.']);
            }
            if ($kind === 'speaking' && $answer !== null && $answer !== '' && ($answer !== 'recorded' || empty($attempt->recordings[$id]))) {
                throw ValidationException::withMessages(['answers' => 'Upload your recording before submitting.']);
            }
        }

        return $data['answers'];
    }

    public function record(Request $request, ExamAttempt $examAttempt, string $questionId): JsonResponse
    {
        $this->authorizeAttempt($examAttempt);
        $question = collect($examAttempt->questions_snapshot)->firstWhere('id', (int) $questionId);
        abort_unless(($question['kind'] ?? null) === 'speaking', 404);
        $request->validate(['recording' => 'required|file|mimetypes:audio/webm,video/webm,audio/ogg,application/ogg,audio/wav,audio/x-wav,audio/mpeg,audio/mp4,video/mp4|max:20480']);
        $path = $request->file('recording')->store('exam-recordings', 'local');
        try {
            DB::transaction(function () use ($examAttempt, $questionId, $path) {
                $attempt = ExamAttempt::whereKey($examAttempt->id)->lockForUpdate()->firstOrFail();
                abort_if($attempt->submitted_at || ! $attempt->expires_at->isFuture(), 409, 'This attempt has ended.');
                abort_unless($attempt->started_at, 409, 'Enter the exam before recording answers.');
                $recordings = $attempt->recordings ?? [];
                $old = $recordings[$questionId] ?? null;
                $recordings[$questionId] = $path;
                $answers = $attempt->answers ?? [];
                $answers[$questionId] = 'recorded';
                $attempt->update(['recordings' => $recordings, 'answers' => $answers]);
                if ($old) {
                    Storage::disk('local')->delete($old);
                }
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return response()->json(['saved' => true]);
    }

    public function recording(ExamAttempt $examAttempt, string $questionId)
    {
        abort_unless($examAttempt->access->user_id === auth()->id(), 403);
        $path = $examAttempt->recordings[$questionId] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Content-Disposition' => 'inline']);
    }
}
