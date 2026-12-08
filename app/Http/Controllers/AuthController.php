<?php

namespace App\Http\Controllers;

use App\Support\ExamTrack;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    public function choose(Request $request): Response|RedirectResponse
    {
        if ($request->user()) {
            return redirect($request->user()->isStaff() ? '/dashboard' : '/exam/'.$request->user()->exam_track);
        }

return Inertia::render('Portals');
    }

    public function show(Request $request): Response|RedirectResponse
    {
        if ($request->user()) {
            return redirect($request->user()->isStaff() ? '/dashboard' : '/exam/'.$request->user()->exam_track);
        }

        return Inertia::render('Login', ['portal' => $request->is('admin/*') ? 'admin' : 'exam']);
    }

    public function login(Request $request): RedirectResponse
    {
        $admin = $request->is('admin/*');
        $data = $request->validate(['email' => $admin ? 'required|email|max:255' : 'required|string|max:255', 'password' => 'required|string'], $admin ? [] : [
            'email.required' => 'Enter your username.', 'email.max' => 'Your username must not exceed 255 characters.',
            'password.required' => 'Enter your password.',
        ]);
        $track = ExamTrack::current();
        $key = 'login:'.($admin ? 'staff' : $track).':'.strtolower($data['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => $admin ? 'Thử lại sau '.RateLimiter::availableIn($key).' giây.' : 'Please try again in '.RateLimiter::availableIn($key).' seconds.']);
        }
        $credentials = ['email' => $data['email'], 'password' => $data['password'], 'is_active' => true, 'role' => $admin ? ['admin', 'teacher'] : ['student']];
        if (! $admin) {
            $credentials['exam_track'] = $track;
        }
        if (! Auth::attempt($credentials)) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['email' => $admin ? 'Tài khoản hoặc mật khẩu không đúng, đã bị khóa hoặc không thuộc phần thi này.' : 'Your username or password is incorrect, your account is inactive, or it does not belong to this exam portal.']);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->forget('url.intended');

        return redirect($admin ? '/dashboard' : ($request->is('exam/login') ? '/exam' : '/exam/'.$track));
    }

    public function logout(Request $request): RedirectResponse
    {
        $url = $request->user()?->isStaff() ? '/admin/login' : '/exam/'.($request->user()?->exam_track ?? 'toeic').'/login';
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect($url);
    }
}
