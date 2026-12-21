<?php

namespace Tests\Feature\Policies;

use App\Models\User;
use App\Models\VaultFolder;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class VaultFolderPolicyTest extends TestCase
{
    public function test_owner_can_view_update_and_delete_a_folder(): void
    {
        $owner = User::factory()->create();
        $folder = $owner->vaultFolders()->create([
            'encrypted_name' => 'encrypted-folder-name',
            'iv' => 'folder-iv',
            'sort_order' => 0,
        ]);

        $gate = Gate::forUser($owner);

        $this->assertTrue($gate->allows('view', $folder));
        $this->assertTrue($gate->allows('update', $folder));
        $this->assertTrue($gate->allows('delete', $folder));
    }

    public function test_other_users_cannot_view_update_or_delete_a_folder(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create(['role' => 'admin']);
        $folder = $owner->vaultFolders()->create([
            'encrypted_name' => 'encrypted-folder-name',
            'iv' => 'folder-iv',
            'sort_order' => 0,
        ]);

        $gate = Gate::forUser($otherUser);

        $this->assertFalse($gate->allows('view', $folder));
        $this->assertFalse($gate->allows('update', $folder));
        $this->assertFalse($gate->allows('delete', $folder));
    }

    public function test_user_can_create_only_a_folder_owned_by_that_user(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $folder = new VaultFolder([
            'user_id' => $owner->id,
            'encrypted_name' => 'encrypted-folder-name',
            'iv' => 'folder-iv',
        ]);

        $this->assertTrue(Gate::forUser($owner)->allows('create', $folder));
        $this->assertFalse(Gate::forUser($otherUser)->allows('create', $folder));
    }
}
