import assert from 'node:assert/strict';
import { test } from 'node:test';
import { webcrypto } from 'node:crypto';
import {
    PASSPHRASE_WORDS,
    calculateEntropy,
    generatePassword,
    generatePassphrase,
} from '../../resources/js/vault-generator.js';

globalThis.crypto ??= webcrypto;
globalThis.window ??= { crypto: globalThis.crypto };

test('password generation honors requested length and includes every enabled character set', () => {
    const password = generatePassword({
        length: 32,
        uppercase: true,
        lowercase: true,
        numbers: true,
        symbols: true,
    });

    assert.equal(password.length, 32);
    assert.match(password, /[A-Z]/);
    assert.match(password, /[a-z]/);
    assert.match(password, /[0-9]/);
    assert.match(password, /[^A-Za-z0-9]/);
});

test('password generation excludes ambiguous characters and falls back when all sets are disabled', () => {
    const password = generatePassword({
        length: 40,
        uppercase: true,
        lowercase: true,
        numbers: true,
        symbols: true,
        excludeAmbiguous: true,
    });
    const fallbackPassword = generatePassword({
        length: 12,
        uppercase: false,
        lowercase: false,
        numbers: false,
        symbols: false,
    });

    assert.doesNotMatch(password, /[IOlo01]/);
    assert.equal(fallbackPassword.length, 12);
    assert.match(fallbackPassword, /^[a-z]+$/);
});

test('password lengths are bounded to the supported minimum and maximum', () => {
    assert.equal(generatePassword({ length: 1 }).length, 12);
    assert.equal(generatePassword({ length: 100 }).length, 64);
});

test('passphrase generation honors count, separator, capitalization, and optional number', () => {
    const phrase = generatePassphrase({
        wordCount: 5,
        separator: '.',
        capitalize: false,
        includeNumber: false,
    });
    const words = phrase.split('.');
    const numberedPhrase = generatePassphrase({
        wordCount: 3,
        separator: '_',
        capitalize: true,
        includeNumber: true,
    });
    const numberedParts = numberedPhrase.split('_');

    assert.equal(words.length, 5);
    assert.ok(words.every((word) => PASSPHRASE_WORDS.includes(word)));
    assert.equal(numberedParts.length, 3);
    assert.equal(numberedParts.filter((word) => /\d{2}$/.test(word)).length, 1);
    assert.ok(numberedParts.every((word) => /^[A-Z][a-z]+\d{0,2}$/.test(word)));
});

test('passphrase count is bounded and unknown separators use a hyphen', () => {
    const phrase = generatePassphrase({ wordCount: 99, separator: '/' });

    assert.equal(phrase.split('-').length, 8);
});

test('entropy estimates reflect the selected mode and return the expected strength band', () => {
    const passwordEntropy = calculateEntropy('A'.repeat(24));
    const passphraseEntropy = calculateEntropy('', { mode: 'passphrase', wordCount: 8 });
    const emptyEntropy = calculateEntropy('');

    assert.ok(passwordEntropy.bits > 100);
    assert.equal(passwordEntropy.label, 'HIVE-GRADE');
    assert.ok(passphraseEntropy.bits >= 60);
    assert.equal(passphraseEntropy.label, 'STRONG');
    assert.deepEqual(emptyEntropy, { bits: 0, label: 'FAIR' });
});
