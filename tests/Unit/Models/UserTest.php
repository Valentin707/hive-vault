<?php

namespace Tests\Unit\Models;

use App\Models\User;
use PHPUnit\Framework\TestCase;

class UserTest extends TestCase
{
    public function test_admin_role_is_recognized(): void
    {
        $user = new User(['role' => 'admin']);

        $this->assertTrue($user->isAdmin());
    }

    public function test_operator_role_is_not_recognized_as_admin(): void
    {
        $user = new User(['role' => 'operator']);

        $this->assertFalse($user->isAdmin());
    }

    public function test_serialization_hides_vault_key_material(): void
    {
        $user = new User(['role' => 'admin']);
        $user->forceFill([
            'vault_salt' => 'private-vault-salt',
            'vault_verifier' => 'private-vault-verifier',
        ]);

        $attributes = $user->toArray();

        $this->assertArrayNotHasKey('vault_salt', $attributes);
        $this->assertArrayNotHasKey('vault_verifier', $attributes);
    }
}
