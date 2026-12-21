import assert from 'node:assert/strict';
import { test } from 'node:test';
import { webcrypto } from 'node:crypto';
import { decryptData, deriveKey, encryptData, generateVaultSalt } from '../../resources/js/vault-crypto.js';
import { registerVaultWorkspace } from '../../resources/js/vault-workspace.js';

globalThis.crypto ??= webcrypto;
globalThis.window ??= {
    crypto: globalThis.crypto,
    clearTimeout() {},
};

function createWorkspace() {
    let factory;

    registerVaultWorkspace({
        data(name, callback) {
            assert.equal(name, 'vaultWorkspace');
            factory = callback;
        },
    });

    return factory();
}

async function encryptItem(cryptoKey, id, title, payload, extra = {}) {
    const encryptedTitle = await encryptData(cryptoKey, title);
    const encryptedPayload = await encryptData(cryptoKey, JSON.stringify(payload));

    return {
        id,
        type: 'login',
        folder_id: null,
        is_favorite: false,
        deleted_at: null,
        ...extra,
        encrypted_title: encryptedTitle.ciphertext,
        title_iv: encryptedTitle.iv,
        encrypted_payload: encryptedPayload.ciphertext,
        payload_iv: encryptedPayload.iv,
    };
}

test('workspace loading decrypts labels locally and keeps unreadable records isolated', async () => {
    const cryptoKey = await deriveKey('workspace test password', generateVaultSalt());
    const encryptedItem = await encryptItem(cryptoKey, 'item-1', 'Bank account', { username: 'operator' });
    const encryptedFolderName = await encryptData(cryptoKey, 'Finance');
    const workspace = createWorkspace();

    workspace.cryptoKey = cryptoKey;
    workspace.$wire = {
        async loadWorkspace() {
            return {
                items: [encryptedItem, { ...encryptedItem, id: 'item-2', encrypted_title: '%%%bad%%%' }],
                folders: [{
                    id: 'folder-1',
                    encrypted_name: encryptedFolderName.ciphertext,
                    iv: encryptedFolderName.iv,
                }],
            };
        },
    };

    await workspace.loadWorkspace();

    assert.equal(workspace.isLoading, false);
    assert.equal(workspace.items[0].title, 'Bank account');
    assert.equal(workspace.items[1].title, 'UNREADABLE ITEM');
    assert.equal(workspace.folders[0].name, 'Finance');
    assert.equal(Object.hasOwn(workspace.items[0], 'payload'), false);
    assert.equal(Object.hasOwn(workspace.encryptedItems[0], 'title'), false);
});

test('selecting an item decrypts its payload and records a view event', async () => {
    const cryptoKey = await deriveKey('workspace test password', generateVaultSalt());
    const encryptedItem = await encryptItem(cryptoKey, 'item-1', 'Email', {
        username: 'operator@example.test',
        password: 'secret-value',
    });
    const workspace = createWorkspace();
    let viewedItemId = null;

    workspace.cryptoKey = cryptoKey;
    workspace.workspaceVersion = 2;
    workspace.items = [{ ...encryptedItem, title: 'Email' }];
    workspace.$wire = {
        async logAccess(itemId, action) {
            viewedItemId = itemId;
            assert.equal(action, 'item_viewed');

            return { id: itemId, last_accessed_at: '2026-01-02T03:04:05+00:00' };
        },
    };

    await workspace.selectItem('item-1');
    await Promise.resolve();

    assert.equal(viewedItemId, 'item-1');
    assert.equal(workspace.inspectorMode, 'view');
    assert.equal(workspace.selectedItem.payload.username, 'operator@example.test');
    assert.equal(workspace.selectedItem.payload.password, 'secret-value');
});

test('saving an item encrypts its title and payload before sending them to Livewire', async () => {
    const cryptoKey = await deriveKey('workspace test password', generateVaultSalt());
    const workspace = createWorkspace();
    const itemId = 'created-item';
    let savedArguments = null;

    workspace.cryptoKey = cryptoKey;
    workspace.workspaceVersion = 1;
    workspace.form = {
        ...workspace.form,
        title: 'Personal email',
        username: 'operator@example.test',
        password: 'private-password',
        url: 'https://mail.example.test',
        notes: 'encrypted note',
    };
    workspace.$wire = {
        async saveItem(...arguments_) {
            savedArguments = arguments_;
            const [, type, folderId, isFavorite, encryptedTitle, titleIv, encryptedPayload, payloadIv] = arguments_;

            return {
                id: itemId,
                type,
                folder_id: folderId,
                is_favorite: isFavorite,
                encrypted_title: encryptedTitle,
                title_iv: titleIv,
                encrypted_payload: encryptedPayload,
                payload_iv: payloadIv,
                deleted_at: null,
            };
        },
    };

    await workspace.saveCurrentItem();

    assert.ok(savedArguments);
    assert.equal(savedArguments[0], null);
    assert.equal(savedArguments[1], 'login');
    assert.equal(workspace.isSaving, false);
    assert.equal(workspace.inspectorMode, 'view');
    assert.equal(workspace.selectedItem.title, 'Personal email');
    assert.equal(workspace.selectedItem.payload.password, 'private-password');
    assert.equal(Object.hasOwn(workspace.encryptedItems[0], 'title'), false);
    assert.notEqual(savedArguments[4], 'Personal email');
    assert.notEqual(savedArguments[6], JSON.stringify({
        username: 'operator@example.test',
        password: 'private-password',
        url: 'https://mail.example.test',
        notes: 'encrypted note',
    }));
    assert.equal(await decryptData(cryptoKey, savedArguments[4], savedArguments[5]), 'Personal email');
    assert.deepEqual(JSON.parse(await decryptData(cryptoKey, savedArguments[6], savedArguments[7])), {
        username: 'operator@example.test',
        password: 'private-password',
        url: 'https://mail.example.test',
        notes: 'encrypted note',
    });
});

test('form validation rejects unsafe login URLs and filters omit trashed items', () => {
    const workspace = createWorkspace();
    workspace.form = {
        ...workspace.form,
        title: 'Unsafe login',
        username: 'operator',
        password: 'secret',
        url: 'javascript:alert(1)',
    };

    assert.equal(workspace.validateItemForm(), false);
    assert.ok(workspace.formErrors.includes('ENTER A VALID HTTP OR HTTPS URL.'));

    workspace.items = [
        { id: 'item-1', title: 'Alpha', type: 'login', is_favorite: true, deleted_at: null },
        { id: 'item-2', title: 'Beta', type: 'note', is_favorite: false, deleted_at: null },
        { id: 'item-3', title: 'Archived', type: 'login', is_favorite: false, deleted_at: '2026-01-01T00:00:00+00:00' },
    ];
    workspace.searchQuery = 'alp';

    assert.deepEqual(workspace.visibleItems.map((item) => item.id), ['item-1']);
    assert.equal(workspace.activeItemCount, 2);
    assert.equal(workspace.favoriteCount, 1);
    assert.equal(workspace.trashCount, 1);
});
