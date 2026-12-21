<?php

namespace Tests\Feature\Http;

use App\Livewire\VaultGate;
use App\Models\User;
use Tests\TestCase;

class AuthenticatedRoutesTest extends TestCase
{
    public function test_guest_is_redirected_to_login_from_dashboard(): void
    {
        $this->get(route('dashboard'))->assertRedirectToRoute('login');
    }

    public function test_authenticated_user_is_redirected_from_root_to_dashboard(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertRedirectToRoute('dashboard');
    }

    public function test_authenticated_user_can_render_the_dashboard_and_vault_gate(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewIs('dashboard')
            ->assertSeeLivewire(VaultGate::class);
    }
}
