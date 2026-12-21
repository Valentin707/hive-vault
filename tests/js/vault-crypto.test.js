import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import { webcrypto } from 'node:crypto';
import {
    clearSessionKey,
    decryptData,
    deriveKey,
    discardDerivedKey,
    encryptData,
    generateVaultSalt,
    importSessionKey,
    persistSessionKey,
    startAutoLock,
} from '../../resources/js/vault-crypto.js';

globalThis.crypto ??= webcrypto;

const sessionValues = new Map();
globalThis.sessionStorage = {
    getItem(key) {
        return sessionValues.get(key) ?? null;
    },
    setItem(key, value) {
        sessionValues.set(key, String(value));
    },
    removeItem(key) {
        sessionValues.delete(key);
    },
};

afterEach(() => {
    sessionValues.clear();
});

test('vault salt contains 32 cryptographically random bytes', () => {
    const salt = generateVaultSalt();

    assert.equal(Buffer.from(salt, 'base64').length, 32);
});

test('derived keys encrypt, authenticate, persist, and restore vault data', async () => {
    const key = await deriveKey('correct horse battery staple', generateVaultSalt());
    const plaintext = JSON.stringify({ username: 'operator', password: 'secret-value' });
    const encrypted = await encryptData(key, plaintext);

    assert.equal(Buffer.from(encrypted.iv, 'base64').length, 12);
    assert.equal(await decryptData(key, encrypted.ciphertext, encrypted.iv), plaintext);

    const tamperedCiphertext = Buffer.from(encrypted.ciphertext, 'base64');
    tamperedCiphertext[0] ^= 0xff;
    await assert.rejects(
        () => decryptData(key, tamperedCiphertext.toString('base64'), encrypted.iv),
        /Authentication failed/,
    );
    await assert.rejects(() => decryptData(key, encrypted.ciphertext, Buffer.from('short').toString('base64')), /invalid/);

    await persistSessionKey(key, 'hive-vault-test-key');
    const restoredKey = await importSessionKey('hive-vault-test-key');

    assert.ok(restoredKey);
    assert.equal(await decryptData(restoredKey, encrypted.ciphertext, encrypted.iv), plaintext);
    assert.equal(await importSessionKey('missing-key'), null);

    clearSessionKey('hive-vault-test-key');
    assert.equal(sessionStorage.getItem('hive-vault-test-key'), null);
});

test('invalid vault salts and invalid stored session keys are rejected and cleared', async () => {
    await assert.rejects(
        () => deriveKey('master password', Buffer.from('short').toString('base64')),
        /vault salt is invalid/,
    );

    sessionStorage.setItem('hive-vault-invalid-key', Buffer.from('short').toString('base64'));

    assert.equal(await importSessionKey('hive-vault-invalid-key'), null);
    assert.equal(sessionStorage.getItem('hive-vault-invalid-key'), null);
});

test('discarded derived keys cannot be persisted in session storage', async () => {
    const key = await deriveKey('correct horse battery staple', generateVaultSalt());

    discardDerivedKey(key);

    await assert.rejects(
        () => persistSessionKey(key, 'hive-vault-discarded-key'),
        /cannot be persisted/,
    );
});

test('disabled auto-lock reports no countdown and installs no activity listeners', () => {
    const ticks = [];
    const stop = startAutoLock(0, () => assert.fail('disabled auto-lock must not time out'), (seconds) => ticks.push(seconds));

    assert.deepEqual(ticks, [0]);
    assert.equal(typeof stop, 'function');
    stop();
});

test('auto-lock resets on activity and removes timers and listeners on timeout', () => {
    const originalWindow = globalThis.window;
    const originalDocument = globalThis.document;
    const originalNow = Date.now;
    const windowListeners = new Map();
    const documentListeners = new Map();
    const ticks = [];
    let now = 0;
    let intervalCallback;
    let intervalCleared = false;
    let timeoutCount = 0;

    const addListener = (listeners, eventName, handler) => {
        const handlers = listeners.get(eventName) ?? new Set();
        handlers.add(handler);
        listeners.set(eventName, handlers);
    };
    const removeListener = (listeners, eventName, handler) => listeners.get(eventName)?.delete(handler);
    const dispatch = (listeners, eventName) => {
        for (const handler of listeners.get(eventName) ?? []) {
            handler();
        }
    };

    globalThis.window = {
        addEventListener: (eventName, handler) => addListener(windowListeners, eventName, handler),
        removeEventListener: (eventName, handler) => removeListener(windowListeners, eventName, handler),
        setInterval(handler, milliseconds) {
            assert.equal(milliseconds, 1000);
            intervalCallback = handler;

            return 42;
        },
        clearInterval(intervalId) {
            assert.equal(intervalId, 42);
            intervalCleared = true;
        },
    };
    globalThis.document = {
        addEventListener: (eventName, handler) => addListener(documentListeners, eventName, handler),
        removeEventListener: (eventName, handler) => removeListener(documentListeners, eventName, handler),
    };
    Date.now = () => now;

    try {
        startAutoLock(1, () => {
            timeoutCount += 1;
        }, (seconds) => ticks.push(seconds));

        assert.equal(windowListeners.get('pointerdown')?.size, 1);
        assert.equal(documentListeners.get('visibilitychange')?.size, 1);

        now = 15_000;
        dispatch(windowListeners, 'pointerdown');
        now = 60_000;
        intervalCallback();
        assert.equal(ticks.at(-1), 15);

        now = 74_999;
        intervalCallback();
        assert.equal(ticks.at(-1), 1);

        now = 75_000;
        intervalCallback();

        assert.equal(timeoutCount, 1);
        assert.equal(ticks.at(-1), 0);
        assert.equal(intervalCleared, true);
        assert.equal(windowListeners.get('pointerdown')?.size, 0);
        assert.equal(documentListeners.get('visibilitychange')?.size, 0);
    } finally {
        Date.now = originalNow;

        if (originalWindow === undefined) {
            delete globalThis.window;
        } else {
            globalThis.window = originalWindow;
        }

        if (originalDocument === undefined) {
            delete globalThis.document;
        } else {
            globalThis.document = originalDocument;
        }
    }
});
