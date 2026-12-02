<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('login:127.0.0.1|victim@example.com');
        RateLimiter::clear('login-ip:127.0.0.1');
    }

    public function test_repeated_failures_lock_the_account_out(): void
    {
        User::factory()->create(['email' => 'victim@example.com', 'status' => 'active']);

        $component = Livewire::test(\App\Livewire\Auth\Login::class)
            ->set('email', 'victim@example.com');

        // خمس محاولات مسموحة، تُرجع خطأ بيانات الاعتماد
        for ($i = 0; $i < 5; $i++) {
            $component->set('password', 'wrong-'.$i)->call('login');
        }
        $this->assertGuest();

        // السادسة تُقابَل بالقفل لا بخطأ بيانات الاعتماد
        $component->set('password', 'wrong-again')->call('login')
            ->assertHasErrors('email');

        $this->assertTrue(
            RateLimiter::tooManyAttempts('login:127.0.0.1|victim@example.com', 5),
            'لم يُفعَّل القفل بعد خمس محاولات فاشلة'
        );
    }

    public function test_a_locked_out_attacker_cannot_get_in_with_the_right_password(): void
    {
        User::factory()->create([
            'email'    => 'victim@example.com',
            'password' => 'correct-horse',
            'status'   => 'active',
        ]);

        $component = Livewire::test(\App\Livewire\Auth\Login::class)
            ->set('email', 'victim@example.com');

        for ($i = 0; $i < 5; $i++) {
            $component->set('password', 'wrong-'.$i)->call('login');
        }

        // حتى بكلمة المرور الصحيحة: القفل يسبق التحقق
        $component->set('password', 'correct-horse')->call('login');

        $this->assertFalse(auth()->check(), 'لم يمنع القفلُ الدخولَ بكلمة مرور صحيحة');
    }

    public function test_a_successful_login_clears_the_counter(): void
    {
        User::factory()->create([
            'email'    => 'victim@example.com',
            'password' => 'correct-horse',
            'status'   => 'active',
        ]);

        Livewire::test(\App\Livewire\Auth\Login::class)
            ->set('email', 'victim@example.com')
            ->set('password', 'wrong')->call('login')
            ->set('password', 'correct-horse')->call('login');

        $this->assertAuthenticated();
        $this->assertFalse(RateLimiter::tooManyAttempts('login:127.0.0.1|victim@example.com', 1));
    }

    public function test_a_disabled_account_also_counts_towards_the_limit(): void
    {
        // وإلا صار الحساب المعطَّل منفذ تخمين بلا حد
        User::factory()->create([
            'email'    => 'disabled@example.com',
            'password' => 'correct-horse',
            'status'   => 'inactive',
        ]);

        Livewire::test(\App\Livewire\Auth\Login::class)
            ->set('email', 'disabled@example.com')
            ->set('password', 'correct-horse')
            ->call('login');

        $this->assertGuest();
        $this->assertTrue(RateLimiter::attempts('login:127.0.0.1|disabled@example.com') > 0);
    }
}
