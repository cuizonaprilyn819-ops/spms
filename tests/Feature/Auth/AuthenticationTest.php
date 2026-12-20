<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->withSession(['_old_input' => ['email' => 'previous@example.test']])->get('/login');

        $response->assertOk()->assertDontSee('previous@example.test')
            ->assertSee('data-spms-login', false)->assertDontSee('name="remember"', false)
            ->assertDontSee('autocomplete="username"', false)->assertDontSee('autocomplete="current-password"', false);
        $html = $response->getContent();
        $this->assertMatchesRegularExpression('/<form\b[^>]*autocomplete="off"[^>]*data-spms-login/', $html);
        foreach (['email', 'password'] as $name) {
            $this->assertMatchesRegularExpression('/<input\b[^>]*name="'.$name.'"[^>]*autocomplete="off"/', $html);
            $this->assertDoesNotMatchRegularExpression('/<input\b[^>]*name="'.$name.'"[^>]*\bvalue="/', $html);
        }
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function test_home_redirects_guests_to_login(): void
    {
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_home_redirects_signed_in_users_to_dashboard(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertRedirect(route('dashboard'));
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            'remember' => 'on',
        ]);

        $this->assertAuthenticated();
        $response->assertCookieMissing(auth('web')->getRecallerName());
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect(route('login'));
        $this->get('/dashboard')->assertRedirect(route('login'));
    }
}
