<?php

namespace Tests\Feature\Livewire;

use App\Livewire\VaultGate;
use App\Models\User;
use App\Models\VaultAuditLog;
use App\Models\VaultFolder;
use App\Models\VaultItem;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VaultGateTest extends TestCase
{
    public function test_authenticated_user_can_initialize_the_vault_and_records_an_audit_event(): void
    {
        $user = User::factory()->create();
        $salt = $this->validSalt();
        $verifier = $this->validVerifier();
        $this->actingAs($user);

        Livewire::test(VaultGate::class)->call('initializeVault', $salt, $verifier);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'vault_salt' => $salt,
            'vault_verifier' => $verifier,
        ]);
        $this->assertDatabaseHas('vault_audit_logs', [
            'user_id' => $user->id,
            'action' => VaultAuditLog::VAULT_INITIALIZED,
        ]);
    }

    public function test_vault_initialization_rejects_a_salt_that_is_not_32_bytes(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('initializeVault', base64_encode(str_repeat('s', 31)), $this->validVerifier())
            ->assertHasErrors('vault');

        $this->assertDatabaseMissing('vault_audit_logs', [
            'user_id' => $user->id,
            'action' => VaultAuditLog::VAULT_INITIALIZED,
        ]);
    }

    public function test_vault_initialization_rejects_malformed_verifier_data(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(VaultGate::class)
            ->call('initializeVault', $this->validSalt(), '{"ciphertext":"bad","iv":"bad"}')
            ->assertHasErrors('vault');
    }

    public function test_repeating_the_same_vault_initialization_is_idempotent(): void
    {
        $salt = $this->validSalt();
        $verifier = $this->validVerifier();
        $user = $this->createVaultUser(['vault_salt' => $salt, 'vault_verifier' => $verifier]);
        $this->actingAs($user);

        Livewire::test(VaultGate::class)->call('initializeVault', $salt, $verifier);

        $this->assertSame(0, VaultAuditLog::query()->where('user_id', $user->id)->count());
    }

    public function test_vault_cannot_be_reinitialized_with_different_key_material(): void
    {
        $user = $this->createVaultUser();
        $originalSalt = $user->vault_salt;
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call(
                'initializeVault',
                base64_encode(str_repeat('x', 32)),
                json_encode([
                    'ciphertext' => base64_encode(str_repeat('y', 16)),
                    'iv' => $this->validIv(),
                ], JSON_THROW_ON_ERROR),
            )
            ->assertStatus(409);

        $this->assertSame($originalSalt, $user->fresh()->vault_salt);
    }

    public static function supportedAutoLockValues(): array
    {
        return [
            'disabled' => [0],
            'one minute' => [1],
            'five minutes' => [5],
            'fifteen minutes' => [15],
            'thirty minutes' => [30],
            'sixty minutes' => [60],
        ];
    }

    #[DataProvider('supportedAutoLockValues')]
    public function test_security_settings_accept_supported_auto_lock_values(int $minutes): void
    {
        $user = $this->createVaultUser();
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('updateSecuritySettings', $minutes)
            ->assertReturned(fn (mixed $result): bool => $result === $minutes);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'vault_auto_lock_minutes' => $minutes,
        ]);
    }

    public function test_security_settings_reject_unsupported_auto_lock_values(): void
    {
        $user = $this->createVaultUser();
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('updateSecuritySettings', 10)
            ->assertHasErrors('autoLockMinutes');

        $this->assertSame(15, $user->fresh()->vault_auto_lock_minutes);
    }

    public function test_vault_actions_require_a_signed_in_user_with_initialized_vault_material(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(VaultGate::class)
            ->call('updateSecuritySettings', 5)
            ->assertForbidden();
    }

    public function test_unlock_and_lock_actions_create_audit_events(): void
    {
        $user = $this->createVaultUser();
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('recordVaultUnlocked')
            ->call('recordVaultLocked');

        $this->assertDatabaseHas('vault_audit_logs', [
            'user_id' => $user->id,
            'action' => VaultAuditLog::VAULT_UNLOCKED,
        ]);
        $this->assertDatabaseHas('vault_audit_logs', [
            'user_id' => $user->id,
            'action' => VaultAuditLog::VAULT_LOCKED,
        ]);
    }

    public static function validItemTypes(): array
    {
        return [
            'login' => ['login'],
            'ssh' => ['ssh'],
            'database' => ['database'],
            'note' => ['note'],
        ];
    }

    #[DataProvider('validItemTypes')]
    public function test_user_can_create_each_supported_encrypted_item_type(string $type): void
    {
        $user = $this->createVaultUser();
        $this->actingAs($user);
        $ciphertext = $this->validCiphertext();
        $iv = $this->validIv();

        Livewire::test(VaultGate::class)
            ->call('saveItem', null, $type, null, false, $ciphertext, $iv, $ciphertext, $iv)
            ->assertReturned(fn (mixed $item): bool => is_array($item)
                && ($item['type'] ?? null) === $type
                && ($item['encrypted_title'] ?? null) === $ciphertext
                && ! array_key_exists('title', $item));

        $this->assertDatabaseHas('vault_items', [
            'user_id' => $user->id,
            'type' => $type,
            'encrypted_title' => $ciphertext,
            'encrypted_payload' => $ciphertext,
            'is_favorite' => false,
        ]);
        $this->assertDatabaseHas('vault_audit_logs', [
            'user_id' => $user->id,
            'action' => VaultAuditLog::ITEM_CREATED,
        ]);
    }

    public function test_user_can_update_an_item_without_changing_its_type(): void
    {
        $user = $this->createVaultUser();
        $item = $this->createItem($user);
        $this->actingAs($user);
        $updatedCiphertext = base64_encode(str_repeat('u', 16));

        Livewire::test(VaultGate::class)
            ->call('saveItem', $item->id, 'login', null, true, $updatedCiphertext, $this->validIv(), $updatedCiphertext, $this->validIv());

        $this->assertDatabaseHas('vault_items', [
            'id' => $item->id,
            'encrypted_title' => $updatedCiphertext,
            'is_favorite' => true,
            'type' => 'login',
        ]);
        $this->assertDatabaseHas('vault_audit_logs', [
            'vault_item_id' => $item->id,
            'action' => VaultAuditLog::ITEM_UPDATED,
        ]);
    }

    public function test_user_cannot_change_an_items_type_after_creation(): void
    {
        $user = $this->createVaultUser();
        $item = $this->createItem($user);
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('saveItem', $item->id, 'ssh', null, false, $this->validCiphertext(), $this->validIv(), $this->validCiphertext(), $this->validIv())
            ->assertHasErrors('type');

        $this->assertSame('login', $item->fresh()->type);
        $this->assertSame(0, VaultAuditLog::query()->where('vault_item_id', $item->id)->count());
    }

    public function test_item_creation_rejects_invalid_ciphertext(): void
    {
        $user = $this->createVaultUser();
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('saveItem', null, 'login', null, false, 'not-valid-base64!', $this->validIv(), $this->validCiphertext(), $this->validIv())
            ->assertHasErrors('encryptedTitle');

        $this->assertSame(0, VaultItem::query()->where('user_id', $user->id)->count());
    }

    public function test_item_creation_rejects_an_invalid_type(): void
    {
        $user = $this->createVaultUser();
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('saveItem', null, 'unknown', null, false, $this->validCiphertext(), $this->validIv(), $this->validCiphertext(), $this->validIv())
            ->assertHasErrors('type');

        $this->assertSame(0, VaultItem::query()->where('user_id', $user->id)->count());
    }

    public function test_user_cannot_update_another_users_item(): void
    {
        $owner = $this->createVaultUser();
        $otherUser = $this->createVaultUser();
        $item = $this->createItem($owner);
        $this->actingAs($otherUser);

        Livewire::test(VaultGate::class)
            ->call('saveItem', $item->id, 'login', null, true, $this->validCiphertext(), $this->validIv(), $this->validCiphertext(), $this->validIv())
            ->assertNotFound();

        $this->assertFalse($item->fresh()->is_favorite);
    }

    public function test_user_cannot_assign_another_users_folder_to_an_item(): void
    {
        $user = $this->createVaultUser();
        $otherUser = $this->createVaultUser();
        $folder = $this->createFolder($otherUser);
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('saveItem', null, 'login', $folder->id, false, $this->validCiphertext(), $this->validIv(), $this->validCiphertext(), $this->validIv())
            ->assertForbidden();

        $this->assertSame(0, VaultItem::query()->where('user_id', $user->id)->count());
    }

    public function test_workspace_load_returns_only_owned_encrypted_items_and_folders_including_trash(): void
    {
        $user = $this->createVaultUser();
        $otherUser = $this->createVaultUser();
        $activeItem = $this->createItem($user);
        $trashedItem = $this->createItem($user, ['type' => 'note']);
        $trashedItem->delete();
        $this->createItem($otherUser);
        $folder = $this->createFolder($user);
        $this->createFolder($otherUser);
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('loadWorkspace')
            ->assertReturned(function (mixed $workspace) use ($activeItem, $trashedItem, $folder): bool {
                if (! is_array($workspace)
                    || count($workspace['items'] ?? []) !== 2
                    || count($workspace['folders'] ?? []) !== 1
                ) {
                    return false;
                }

                $itemIds = array_column($workspace['items'], 'id');

                return in_array($activeItem->id, $itemIds, true)
                    && in_array($trashedItem->id, $itemIds, true)
                    && ($workspace['folders'][0]['id'] ?? null) === $folder->id
                    && ! array_key_exists('title', $workspace['items'][0]);
            });
    }

    public function test_audit_telemetry_is_scoped_limited_and_omits_user_agent(): void
    {
        $user = $this->createVaultUser();
        $otherUser = $this->createVaultUser();

        for ($index = 0; $index < 51; $index++) {
            $user->vaultAuditLogs()->create([
                'action' => VaultAuditLog::ITEM_VIEWED,
                'ip_address' => '192.0.2.10',
                'user_agent' => 'test-agent',
            ]);
        }

        $otherUser->vaultAuditLogs()->create([
            'action' => VaultAuditLog::ITEM_VIEWED,
            'ip_address' => '192.0.2.11',
            'user_agent' => 'other-agent',
        ]);
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('loadAuditTelemetry')
            ->assertReturned(function (mixed $entries): bool {
                return is_array($entries)
                    && count($entries) === 50
                    && array_keys($entries[0]) === ['id', 'vault_item_id', 'action', 'ip_address', 'created_at']
                    && ! array_key_exists('user_agent', $entries[0]);
            });
    }

    public function test_deleting_and_restoring_an_item_updates_soft_delete_state_and_audit(): void
    {
        $user = $this->createVaultUser();
        $item = $this->createItem($user);
        $this->actingAs($user);
        $component = Livewire::test(VaultGate::class);

        $component->call('deleteItem', $item->id);
        $this->assertSoftDeleted('vault_items', ['id' => $item->id]);
        $this->assertDatabaseHas('vault_audit_logs', [
            'vault_item_id' => $item->id,
            'action' => VaultAuditLog::ITEM_DELETED,
        ]);

        $component->call('restoreItem', $item->id);
        $this->assertDatabaseHas('vault_items', ['id' => $item->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('vault_audit_logs', [
            'vault_item_id' => $item->id,
            'action' => VaultAuditLog::ITEM_UPDATED,
        ]);
    }

    public function test_only_trashed_items_can_be_permanently_deleted(): void
    {
        $user = $this->createVaultUser();
        $item = $this->createItem($user);
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('forceDeleteItem', $item->id)
            ->assertStatus(409);

        $this->assertModelExists($item);
        $this->assertSame(0, VaultAuditLog::query()->where('vault_item_id', $item->id)->count());

        $item->delete();
        Livewire::test(VaultGate::class)->call('forceDeleteItem', $item->id);

        $this->assertModelMissing($item);
        $this->assertDatabaseHas('vault_audit_logs', [
            'user_id' => $user->id,
            'action' => VaultAuditLog::ITEM_DELETED,
            'vault_item_id' => null,
        ]);
    }

    public function test_favorite_toggle_updates_item_and_records_audit(): void
    {
        $user = $this->createVaultUser();
        $item = $this->createItem($user);
        $this->actingAs($user);

        Livewire::test(VaultGate::class)->call('toggleFavorite', $item->id);

        $this->assertTrue($item->fresh()->is_favorite);
        $this->assertDatabaseHas('vault_audit_logs', [
            'vault_item_id' => $item->id,
            'action' => VaultAuditLog::ITEM_UPDATED,
        ]);
    }

    public function test_view_access_updates_last_access_time_and_records_audit(): void
    {
        $user = $this->createVaultUser();
        $item = $this->createItem($user);
        $this->actingAs($user);

        Livewire::test(VaultGate::class)->call('logAccess', $item->id, VaultAuditLog::ITEM_VIEWED);

        $this->assertNotNull($item->fresh()->last_accessed_at);
        $this->assertDatabaseHas('vault_audit_logs', [
            'vault_item_id' => $item->id,
            'action' => VaultAuditLog::ITEM_VIEWED,
        ]);
    }

    public function test_copy_access_records_audit_without_changing_last_access_time(): void
    {
        $user = $this->createVaultUser();
        $item = $this->createItem($user);
        $this->actingAs($user);

        Livewire::test(VaultGate::class)->call('logAccess', $item->id, VaultAuditLog::ITEM_COPIED);

        $this->assertNull($item->fresh()->last_accessed_at);
        $this->assertDatabaseHas('vault_audit_logs', [
            'vault_item_id' => $item->id,
            'action' => VaultAuditLog::ITEM_COPIED,
        ]);
    }

    public function test_access_logging_rejects_unrecognized_actions(): void
    {
        $user = $this->createVaultUser();
        $item = $this->createItem($user);
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('logAccess', $item->id, 'item_deleted')
            ->assertHasErrors('action');

        $this->assertSame(0, VaultAuditLog::query()->where('vault_item_id', $item->id)->count());
    }

    public function test_user_can_create_and_rename_an_encrypted_folder(): void
    {
        $user = $this->createVaultUser();
        $this->actingAs($user);
        $ciphertext = $this->validCiphertext();
        $iv = $this->validIv();

        $created = Livewire::test(VaultGate::class)
            ->call('saveFolder', null, $ciphertext, $iv)
            ->assertReturned(fn (mixed $folder): bool => is_array($folder)
                && ($folder['encrypted_name'] ?? null) === $ciphertext
                && ($folder['sort_order'] ?? null) === 0);

        $folderId = VaultFolder::query()->where('user_id', $user->id)->value('id');
        $updatedCiphertext = base64_encode(str_repeat('r', 16));

        Livewire::test(VaultGate::class)->call('saveFolder', $folderId, $updatedCiphertext, $iv);

        $this->assertDatabaseHas('vault_folders', [
            'id' => $folderId,
            'encrypted_name' => $updatedCiphertext,
            'sort_order' => 0,
        ]);
    }

    public function test_folder_creation_rejects_invalid_encrypted_name_data(): void
    {
        $user = $this->createVaultUser();
        $this->actingAs($user);

        Livewire::test(VaultGate::class)
            ->call('saveFolder', null, 'not-valid-base64!', $this->validIv())
            ->assertHasErrors('encryptedName');

        $this->assertSame(0, VaultFolder::query()->where('user_id', $user->id)->count());
    }

    public function test_user_cannot_rename_or_delete_another_users_folder(): void
    {
        $owner = $this->createVaultUser();
        $otherUser = $this->createVaultUser();
        $folder = $this->createFolder($owner);
        $this->actingAs($otherUser);

        Livewire::test(VaultGate::class)
            ->call('saveFolder', $folder->id, $this->validCiphertext(), $this->validIv())
            ->assertNotFound();
        Livewire::test(VaultGate::class)
            ->call('deleteFolder', $folder->id)
            ->assertNotFound();

        $this->assertModelExists($folder);
    }

    public function test_deleting_a_folder_detaches_its_items(): void
    {
        $user = $this->createVaultUser();
        $folder = $this->createFolder($user);
        $item = $this->createItem($user, ['folder_id' => $folder->id]);
        $this->actingAs($user);

        Livewire::test(VaultGate::class)->call('deleteFolder', $folder->id);

        $this->assertModelMissing($folder);
        $this->assertDatabaseHas('vault_items', ['id' => $item->id, 'folder_id' => null]);
    }

    public function test_invalid_item_identifier_is_rejected_before_lookup(): void
    {
        $this->actingAs($this->createVaultUser());

        Livewire::test(VaultGate::class)
            ->call('toggleFavorite', 'not-a-uuid')
            ->assertHasErrors('itemId');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createVaultUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->forceFill([
            'vault_salt' => $attributes['vault_salt'] ?? $this->validSalt(),
            'vault_verifier' => $attributes['vault_verifier'] ?? $this->validVerifier(),
        ])->save();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createItem(User $user, array $attributes = []): VaultItem
    {
        return $user->vaultItems()->create(array_merge([
            'type' => 'login',
            'encrypted_title' => $this->validCiphertext(),
            'title_iv' => $this->validIv(),
            'encrypted_payload' => $this->validCiphertext(),
            'payload_iv' => $this->validIv(),
            'is_favorite' => false,
        ], $attributes));
    }

    private function createFolder(User $user): VaultFolder
    {
        return $user->vaultFolders()->create([
            'encrypted_name' => $this->validCiphertext(),
            'iv' => $this->validIv(),
            'sort_order' => 0,
        ]);
    }

    private function validSalt(): string
    {
        return base64_encode(str_repeat('s', 32));
    }

    private function validVerifier(): string
    {
        return json_encode([
            'ciphertext' => $this->validCiphertext(),
            'iv' => $this->validIv(),
        ], JSON_THROW_ON_ERROR);
    }

    private function validCiphertext(): string
    {
        return base64_encode(str_repeat('c', 16));
    }

    private function validIv(): string
    {
        return base64_encode(str_repeat('i', 12));
    }
}
