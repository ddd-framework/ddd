<?php

declare(strict_types=1);

/**
 * Framework DEFAULT settings of encrypted columns (`#[DatabaseColumn(encrypted: true, encryptionScope: …)]`). Read per
 * key with `Config::getSetting('Common.Encryption.<key>')`: an application sets a key in its own
 * `config/app/Common/Encryption.php` (or a stage file); a key it leaves out keeps this default. The passwords are
 * secrets and never live here: a scope's headless password is `APP_SECURITY_ENCRYPTION_SCOPE_<SCOPE>_PASSWORD`.
 */
return [
    // Encryption scopes of the application beside Core's EncryptionScope::SCOPE_* constants: scope name => description.
    // A name is upper case words separated by `.` (e.g. 'ADS.OAUTH.TOKENS'); see EncryptionScope::SCOPE_NAME_PATTERN.
    'scopes' => [],
    // false (default): loading a row whose encrypted column no available password opens throws.
    // true: the property stays unset, the entity is recorded in UnreadableEncryptedProperties, and a write that would
    // cover the unset column is refused (a partial write of other columns still runs).
    'leaveUnreadableColumnsUnset' => false,
    // true (default): new values are written with AES-256-GCM (Encrypt::encryptAuthenticated()); false: AES-256-CBC as
    // before. Both are read either way. Releases before the authenticated cipher cannot read a GCM value: an
    // application whose processes run mixed releases keeps false until every process reads both.
    'authenticatedColumnValues' => true,
];
