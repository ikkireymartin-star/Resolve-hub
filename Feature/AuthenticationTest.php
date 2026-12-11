<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_pages_require_authentication(): void
    {
        $this->get(route('reports.index'))
            ->assertRedirect(route('login'));
    }

    public function test_registration_hashes_password_and_does_not_accept_privileged_roles(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Resident User',
            'email' => 'RESIDENT@example.com',
            'password' => 'SafePassword123',
            'password_confirmation' => 'SafePassword123',
            'role' => 'admin',
        ])->assertRedirect(route('reports.index'));

        $user = User::query()->where('email', 'resident@example.com')->firstOrFail();

        $this->assertSame('resident', $user->role);
        $this->assertNotSame('SafePassword123', $user->password);
        $this->assertTrue(Hash::check('SafePassword123', $user->password));
        $this->get(route('reports.index'))->assertOk();
    }

    public function test_login_and_logout_manage_the_authenticated_session(): void
    {
        $user = User::factory()->create([
            'email' => 'member@example.com',
            'password' => Hash::make('SafePassword123'),
        ]);

        $this->post(route('login.store'), [
            'email' => 'MEMBER@example.com',
            'password' => 'SafePassword123',
        ])->assertRedirect(route('reports.index'));

        $this->get(route('reports.index'))->assertOk();

        $this->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->get(route('reports.index'))
            ->assertRedirect(route('login'));
    }

    public function test_login_rejects_bad_credentials_and_throttles_repeated_attempts(): void
    {
        User::factory()->create([
            'email' => 'member@example.com',
            'password' => Hash::make('SafePassword123'),
        ]);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('login.store'), [
                'email' => 'member@example.com',
                'password' => 'incorrect',
            ])->assertSessionHasErrors('email');
        }

        $this->post(route('login.store'), [
            'email' => 'member@example.com',
            'password' => 'incorrect',
        ])->assertTooManyRequests();
    }

    public function test_login_throttles_total_attempts_from_one_ip(): void
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->post(route('login.store'), [
                'email' => "member{$attempt}@example.com",
                'password' => 'incorrect',
            ])->assertSessionHasErrors('email');
        }

        $this->post(route('login.store'), [
            'email' => 'another@example.com',
            'password' => 'incorrect',
        ])->assertTooManyRequests();
    }
}
