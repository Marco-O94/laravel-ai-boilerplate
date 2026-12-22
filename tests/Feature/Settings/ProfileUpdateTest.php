<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get(route('profile.edit'));

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => 'test@example.com',
                'current_password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_is_stored_in_lowercase_so_the_user_can_still_log_in()
    {
        $user = User::factory()->create();

        $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => 'Test@Example.com',
                'current_password' => 'password',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('test@example.com', $user->refresh()->email);

        $this->post(route('logout'));

        $this->post(route('login.store'), [
            'email' => 'Test@Example.com',
            'password' => 'password',
        ]);

        $this->assertAuthenticatedAs($user);
    }

    public function test_email_cannot_be_changed_without_the_current_password()
    {
        $user = User::factory()->create();
        $original = $user->email;

        foreach ([[], ['current_password' => 'wrong-password']] as $extra) {
            $this
                ->actingAs($user)
                ->from(route('profile.edit'))
                ->patch(route('profile.update'), [
                    'name' => 'Test User',
                    'email' => 'attacker@example.com',
                    ...$extra,
                ])
                ->assertSessionHasErrors('current_password')
                ->assertRedirect(route('profile.edit'));
        }

        $this->assertSame($original, $user->refresh()->email);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_password_guesses_on_email_change_are_rate_limited()
    {
        $user = User::factory()->create();

        $attempt = fn () => $this->actingAs($user)->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'attacker@example.com',
            'current_password' => 'wrong-password',
        ]);

        for ($i = 0; $i < 6; $i++) {
            $attempt()->assertSessionHasErrors('current_password');
        }

        $attempt()->assertTooManyRequests();
    }

    public function test_changing_the_password_logs_out_other_sessions()
    {
        $user = User::factory()->admin()->create();

        // First request records the password hash in this session.
        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        // The password changes from another device.
        $user->forceFill(['password' => 'a-new-password'])->save();

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_changing_the_password_keeps_the_current_session()
    {
        $this->actingAs(User::factory()->create())->get(route('profile.edit'))->assertOk();

        $this->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertSessionHasNoErrors();

        $this->get(route('profile.edit'))->assertOk();
    }

    public function test_email_must_be_unique_regardless_of_case()
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('profile.edit'))
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => 'Taken@Example.com',
            ]);

        $response
            ->assertSessionHasErrors('email')
            ->assertRedirect(route('profile.edit'));
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_user_can_delete_their_account()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->delete(route('profile.destroy'), [
                'password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertGuest();
        $this->assertNull($user->fresh());
    }

    public function test_correct_password_must_be_provided_to_delete_account()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('profile.edit'))
            ->delete(route('profile.destroy'), [
                'password' => 'wrong-password',
            ]);

        $response
            ->assertSessionHasErrors('password')
            ->assertRedirect(route('profile.edit'));

        $this->assertNotNull($user->fresh());
    }
}
