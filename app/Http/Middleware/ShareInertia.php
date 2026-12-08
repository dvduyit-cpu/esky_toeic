<?php

namespace App\Http\Middleware;

use App\Models\SoftwareSetting;
use App\Support\ExamTrack;
use Illuminate\Http\Request;
use Inertia\Middleware;

class ShareInertia extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        $english = $request->is('exam', 'exam/*');
        if ($english) {
            app()->setLocale('en');
        }
        return array_merge(parent::share($request), [
            'auth' => ['user' => $request->user()?->only(['id', 'name', 'email', 'role', 'exam_track', 'managed_tracks'])],
            'context' => fn () => ExamTrack::context($english), 'modules' => array_values(ExamTrack::all($english)),
            'branding' => fn () => SoftwareSetting::publicSettings($english),
            'flash' => ['success' => $request->session()->get('success')],
        ]);
    }
}
