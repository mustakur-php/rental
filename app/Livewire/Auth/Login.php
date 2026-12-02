<?php

namespace App\Livewire\Auth;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Component;

class Login extends Component
{
    /** محاولات لكل (عنوان + بريد) — تحمي حساباً بعينه من التخمين */
    private const MAX_PER_ACCOUNT = 5;

    /** محاولات لكل عنوان مهما تغيّر البريد — تحمي من حشو بيانات الاعتماد عبر الحسابات */
    private const MAX_PER_IP = 20;

    private const DECAY_SECONDS = 900; // 15 دقيقة

    public string $email    = '';
    public string $password = '';
    public bool   $remember = false;

    public function login(): void
    {
        $this->validate([
            'email'    => ['required', 'email'],
            'password' => ['required', 'string'],
        ], [
            'email.required'    => 'البريد الإلكتروني إلزامي',
            'email.email'       => 'صيغة البريد الإلكتروني غير صحيحة',
            'password.required' => 'كلمة المرور إلزامية',
        ]);

        if ($wait = $this->lockedOutFor()) {
            $this->addError('email', 'محاولات كثيرة. أعد المحاولة بعد '.ceil($wait / 60).' دقيقة');

            return;
        }

        if (! Auth::attempt(['email' => $this->email, 'password' => $this->password], $this->remember)) {
            $this->recordFailure();
            $this->addError('email', 'البريد الإلكتروني أو كلمة المرور غير صحيحة');

            return;
        }

        // منع المستخدمين المعطّلين من الدخول
        if (! Auth::user()->isActive()) {
            Auth::logout();
            // تُحتسب محاولةً أيضاً: وإلا صار الحساب المعطَّل منفذاً لتخمين بلا حد
            $this->recordFailure();
            $this->addError('email', 'حسابك معطّل، تواصل مع مسؤول النظام');

            return;
        }

        $this->clearFailures();
        session()->regenerate();

        // تسجيل وقت آخر دخول
        Auth::user()->update(['last_login_at' => now()]);

        $this->redirectRoute('dashboard', navigate: true);
    }

    /** ثوانٍ متبقية على القفل، أو 0 إن لم يكن مقفلاً */
    private function lockedOutFor(): int
    {
        foreach ([[$this->accountKey(), self::MAX_PER_ACCOUNT], [$this->ipKey(), self::MAX_PER_IP]] as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return RateLimiter::availableIn($key);
            }
        }

        return 0;
    }

    private function recordFailure(): void
    {
        RateLimiter::hit($this->accountKey(), self::DECAY_SECONDS);
        RateLimiter::hit($this->ipKey(), self::DECAY_SECONDS);
    }

    private function clearFailures(): void
    {
        RateLimiter::clear($this->accountKey());
        RateLimiter::clear($this->ipKey());
    }

    private function accountKey(): string
    {
        return 'login:'.request()->ip().'|'.Str::lower($this->email);
    }

    private function ipKey(): string
    {
        return 'login-ip:'.request()->ip();
    }

    public function render()
    {
        return view('livewire.auth.login')
            ->layout('layouts.guest', ['title' => 'تسجيل الدخول']);
    }
}
