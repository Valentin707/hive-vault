<?php

namespace Tests\Feature\Policies;

use App\Models\User;
use App\Models\VaultItem;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class VaultItemPolicyTest extends TestCase
{
    public function test_owner_can_use_item_abilities_for_an_owned_item(): void
    {
        $owner = User::factory()->create();
        $item = $owner->vaultItems()->create([
            'type' => 'login',
            'encrypted_title' => 'encrypted-title',
            'title_iv' => 'title-iv',
            'encrypted_payload' => 'encrypted-payload',
            'payload_iv' => 'payload-iv',
            'is_favorite' => false,
        ]);

        $gate = Gate::forUser($owner);

        $this->assertTrue($gate->allows('view', $item));
        $this->assertTrue($gate->allows('update', $item));
        $this->assertTrue($gate->allows('delete', $item));
        $this->assertTrue($gate->allows('restore', $item));
        $this->assertTrue($gate->allows('forceDelete', $item));
    }

    public function test_other_users_cannot_use_item_abilities_for_an_owned_item(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create(['role' => 'admin']);
        $item = $owner->vaultItems()->create([
            'type' => 'login',
            'encrypted_title' => 'encrypted-title',
            'title_iv' => 'title-iv',
            'encrypted_payload' => 'encrypted-payload',
            'payload_iv' => 'payload-iv',
            'is_favorite' => false,
        ]);

        $gate = Gate::forUser($otherUser);

        $this->assertFalse($gate->allows('view', $item));
        $this->assertFalse($gate->allows('update', $item));
        $this->assertFalse($gate->allows('delete', $item));
        $this->assertFalse($gate->allows('restore', $item));
        $this->assertFalse($gate->allows('forceDelete', $item));
    }

    public function test_item_creation_requires_the_item_and_folder_to_belong_to_the_user(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $otherFolder = $otherUser->vaultFolders()->create([
            'encrypted_name' => 'encrypted-folder-name',
            'iv' => 'folder-iv',
            'sort_order' => 0,
        ]);
        $item = new VaultItem([
            'user_id' => $owner->id,
            'type' => 'login',
            'folder_id' => $otherFolder->id,
            'encrypted_title' => 'encrypted-title',
            'title_iv' => 'title-iv',
            'encrypted_payload' => 'encrypted-payload',
            'payload_iv' => 'payload-iv',
            'is_favorite' => false,
        ]);

        $this->assertFalse(Gate::forUser($owner)->allows('create', $item));
        $this->assertFalse(Gate::forUser($otherUser)->allows('create', $item));
    }
}
