<?php

namespace Tests\Feature\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

class HiveAuthControllerTest extends TestCase
{
    public function test_login_redirects_a_guest_to_the_hive_provider(): void
    {
        Socialite::fake('hive');

        $this->get(route('login'))->assertRedirect();
    }

    public function test_first_hive_user_is_created_as_admin_and_authenticated(): void
    {
        $hiveUserId = (string) Str::uuid();
        Socialite::fake('hive', SocialiteUser::fake([
            'id' => $hiveUserId,
            'name' => 'Hive Admin',
            'email' => 'admin@example.test',
        ]));

        $response = $this->get(route('auth.callback'));

        $response->assertRedirect('/dashboard');
        $this->assertDatabaseHas('users', [
            'id' => $hiveUserId,
            'name' => 'Hive Admin',
            'email' => 'admin@example.test',
            'role' => 'admin',
        ]);
        $this->assertAuthenticatedAs(User::query()->findOrFail($hiveUserId));
    }

    public function test_later_hive_user_is_created_as_operator(): void
    {
        User::factory()->create();
        $hiveUserId = (string) Str::uuid();
        Socialite::fake('hive', SocialiteUser::fake([
            'id' => $hiveUserId,
            'name' => 'Hive Operator',
            'email' => 'operator@example.test',
        ]));

        $this->get(route('auth.callback'))->assertRedirect('/dashboard');

        $this->assertDatabaseHas('users', [
            'id' => $hiveUserId,
            'role' => 'operator',
        ]);
    }

    public function test_existing_hive_user_details_are_updated_without_changing_role(): void
    {
        $hiveUserId = (string) Str::uuid();
        User::factory()->create([
            'id' => $hiveUserId,
            'name' => 'Old Name',
            'email' => 'old@example.test',
            'role' => 'admin',
        ]);
        Socialite::fake('hive', SocialiteUser::fake([
            'id' => $hiveUserId,
            'name' => 'Updated Name',
            'email' => 'updated@example.test',
        ]));

        $this->get(route('auth.callback'))->assertRedirect('/dashboard');

        $this->assertDatabaseHas('users', [
            'id' => $hiveUserId,
            'name' => 'Updated Name',
            'email' => 'updated@example.test',
            'role' => 'admin',
        ]);
    }

    public function test_logout_invalidates_the_authenticated_session_and_redirects_to_hive(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['vault-session-marker' => 'present']);

        $response = $this->post(route('logout'));

        $response->assertRedirect(config('services.hive.base_url'));
        $this->assertGuest();
        $response->assertSessionMissing('vault-session-marker');
    }
}
