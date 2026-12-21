import assert from 'node:assert/strict';
import { test } from 'node:test';
import { webcrypto } from 'node:crypto';
import { decryptData } from '../../resources/js/vault-crypto.js';
import { registerVaultGate } from '../../resources/js/vault-gate.js';

globalThis.crypto ??= webcrypto;
globalThis.CustomEvent ??= class extends Event {
    constructor(type, options = {}) {
        super(type);
        this.detail = options.detail;
    }
};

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

function createGate() {
    let factory;
    const events = [];
    const listeners = new Map();
    const originalWindow = globalThis.window;

    globalThis.window = {
        addEventListener(eventName, handler) {
            listeners.set(eventName, handler);
        },
        removeEventListener(eventName) {
            listeners.delete(eventName);
        },
        dispatchEvent(event) {
            events.push(event);

            return true;
        },
    };

    registerVaultGate({
        data(name, callback) {
            assert.equal(name, 'vaultGate');
            factory = callback;
        },
    });

    const gate = factory();
    gate.$el = {
        dataset: {
            vaultUserId: 'vault-user-id',
            vaultSalt: '',
            vaultVerifier: '',
            autoLockMinutes: '0',
        },
    };
    gate.$wire = {
        async initializeVault() {},
        async recordVaultUnlocked() {},
        async recordVaultLocked() {},
    };

    return {
        gate,
        events,
        restoreWindow() {
            if (originalWindow === undefined) {
                delete globalThis.window;
            } else {
                globalThis.window = originalWindow;
            }
        },
    };
}

test('vault setup enforces password confirmation and initializes encrypted verification data', async () => {
    sessionValues.clear();
    const fixture = createGate();
    const { gate, events } = fixture;
    let initialization = null;

    try {
        gate.$wire.initializeVault = async (salt, verifier) => {
            initialization = { salt, verifier };
        };
        gate.init();

        assert.equal(gate.stage, 'setup');
        assert.equal(gate.sessionKeyName, 'hive-vault:session-key:vault-user-id');
        gate.masterPassword = 'short';
        gate.passwordConfirmation = 'short';
        assert.equal(gate.canInitialize, false);

        await gate.initializeVault();
        assert.match(gate.errorMessage, /AT LEAST 12 CHARACTERS/);
        assert.equal(initialization, null);

        gate.masterPassword = 'correct horse battery staple';
        gate.passwordConfirmation = gate.masterPassword;
        assert.equal(gate.canInitialize, true);

        await gate.initializeVault();

        assert.equal(gate.stage, 'unlocked');
        assert.equal(gate.masterPassword, '');
        assert.equal(Buffer.from(initialization.salt, 'base64').length, 32);
        assert.equal(gate.vaultSalt, initialization.salt);
        assert.equal(gate.vaultVerifier, initialization.verifier);
        assert.ok(sessionStorage.getItem(gate.sessionKeyName));
        assert.equal(events.at(-1).type, 'hive-vault-unlocked');

        const verifier = JSON.parse(initialization.verifier);
        assert.deepEqual(JSON.parse(await decryptData(gate.cryptoKey, verifier.ciphertext, verifier.iv)), {
            status: 'HIVE_VAULT_VERIFIED',
        });
    } finally {
        fixture.restoreWindow();
        sessionValues.clear();
    }
});

test('locking clears the session key and a correct master password unlocks the vault again', async () => {
    sessionValues.clear();
    const fixture = createGate();
    const { gate, events } = fixture;
    let lockEvents = 0;
    let unlockEvents = 0;

    try {
        gate.$wire.initializeVault = async (salt, verifier) => {
            gate.vaultSalt = salt;
            gate.vaultVerifier = verifier;
        };
        gate.$wire.recordVaultLocked = async () => {
            lockEvents += 1;
        };
        gate.$wire.recordVaultUnlocked = async () => {
            unlockEvents += 1;
        };
        gate.init();
        gate.masterPassword = 'correct horse battery staple';
        gate.passwordConfirmation = gate.masterPassword;
        await gate.initializeVault();

        gate.lockVault();
        assert.equal(gate.stage, 'locked');
        assert.equal(gate.cryptoKey, null);
        assert.equal(sessionStorage.getItem(gate.sessionKeyName), null);
        assert.equal(events.at(-1).type, 'hive-vault-locked');

        gate.masterPassword = 'correct horse battery staple';
        await gate.unlockVault();

        assert.equal(gate.stage, 'unlocked');
        assert.equal(gate.errorMessage, '');
        assert.ok(sessionStorage.getItem(gate.sessionKeyName));
        assert.equal(unlockEvents, 1);
        assert.equal(lockEvents, 1);
    } finally {
        fixture.restoreWindow();
        sessionValues.clear();
    }
});

test('unlock rejects an incorrect master password and clears password input', async () => {
    sessionValues.clear();
    const fixture = createGate();
    const { gate } = fixture;

    try {
        gate.vaultSalt = Buffer.alloc(32, 7).toString('base64');
        gate.vaultVerifier = JSON.stringify({
            ciphertext: Buffer.alloc(32, 4).toString('base64'),
            iv: Buffer.alloc(12, 3).toString('base64'),
        });
        gate.$el.dataset.vaultSalt = gate.vaultSalt;
        gate.$el.dataset.vaultVerifier = gate.vaultVerifier;
        gate.init();
        await gate.restoreUnlockedSession();
        gate.masterPassword = 'incorrect password';

        await gate.unlockVault();

        assert.equal(gate.stage, 'locked');
        assert.equal(gate.cryptoKey, null);
        assert.equal(gate.masterPassword, '');
        assert.match(gate.errorMessage, /ACCESS DENIED/);
        assert.equal(sessionStorage.getItem(gate.sessionKeyName), null);
    } finally {
        fixture.restoreWindow();
        sessionValues.clear();
    }
});
