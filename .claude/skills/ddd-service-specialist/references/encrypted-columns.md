# Encrypted columns, encryption scopes, keyed fingerprints

An entity property declared `#[DatabaseColumn(encrypted: true, encryptionScope: '<SCOPE>')]` is stored encrypted and
decrypted on load. The key is the scope's key ("scope password"); who may open it is decided by holders.

## Scopes and holders

- **Scope:** a row of `EncryptionScope` (`scope` = name, `scopePassword` = the scope key, encrypted with the master
  password). Valid names are `EncryptionScope::getScopes()`: the `SCOPE_*` constants of `EncryptionScope` and the
  scopes declared in the setting `Common.Encryption.scopes` (`EncryptionScope::SETTING_SCOPES`), name => description:

  ```php
  // config/app/Common/Encryption.php of the application
  return ['scopes' => ['ADS.OAUTH.TOKENS' => 'OAuth refresh tokens of connected ad accounts']];
  ```

  A name is upper case words separated by `.` (`EncryptionScope::SCOPE_NAME_PATTERN`); an invalid name throws. The
  application declares them; a module cannot ship its own `config/app/Common/Encryption.php` (Core ships that path),
  so a module that needs a scope names it in its docs and the application declares it.
  `EncryptionScope::getScopeDescription()` gives the constant's docblock or the declared description. Model
  generation refuses an encrypted column whose scope is not among them. The scope row and its holders are created by
  the application (admin screen or a command), never by a migration of the package.
- **Holder:** a row of `EncryptionScopePassword`: the scope key encrypted with the holder's password, found by the
  salted hash of that password. A person holds a scope through the password in the `encryptionPassword` cookie
  (`Encrypt::$password` for the request, also carried by a Messenger message); a headless process (webhook, worker,
  cron) holds it through `APP_SECURITY_ENCRYPTION_SCOPE_<SCOPE>_PASSWORD` (`Encrypt::getEnvironmentPasswordForScope()`,
  dots and dashes become `_`).

## Which password opens a column

`EncryptionScopesService::getAvailablePasswordsForScope($scopeName)` lists the passwords of this process in order:
the request's password, then the scope's environment password.
`EncryptionScopesService::findScopePasswordOfAvailableHolders($scopeName)` tries them in that order and answers the
scope key of the first that holds the scope (null when none does). So an admin who holds other scopes but not this
one does not stop a worker's environment password from opening it. Reads and writes of `DBEntity` both go through it.

## What a load does when no password opens the column

| Setting `Common.Encryption.leaveUnreadableColumnsUnset` (`DBEntity::SETTING_LEAVE_UNREADABLE_ENCRYPTED_COLUMNS_UNSET`) | Result |
|---|---|
| `false` (default) | `UnauthorizedException` (no password at all, or none that holds the scope) |
| `true` | the property stays **unset** (a default such as `= null` is removed), the entity is recorded in `UnreadableEncryptedProperties` with `REASON_NO_SCOPE_PASSWORD`; the rest of the row loads |

The same holds for an authenticated value that fails its check (altered, or written with another key):
`InternalErrorException` by default, `REASON_NOT_DECRYPTABLE` with the setting. A NULL column needs no password.

`UnreadableEncryptedProperties` (per entity object, a `WeakMap`, never serialized):
`UnreadableEncryptedProperties::getUnreadablePropertyNames()`, `UnreadableEncryptedProperties::isPropertyUnreadable()`,
`UnreadableEncryptedProperties::findUnreadableReason()`, `UnreadableEncryptedProperties::recordUnreadableProperty()`,
`UnreadableEncryptedProperties::forgetUnreadableProperty()`; reasons `UnreadableEncryptedProperties::REASON_NO_SCOPE_PASSWORD`,
`UnreadableEncryptedProperties::REASON_NOT_DECRYPTABLE`.

**Writes of such an entity:** `update()` / `insert()` (a full write) throws `UnauthorizedException` ("An entity whose
encrypted property could not be read cannot be written") while a recorded property is still unset: the column would be
written empty. `updatePartialIgnoringRights()` of other columns runs. A property set again (`$row->secret = …`) is
written normally and its record is dropped. A serialized copy (a Messenger payload, a cache entry) carries the record
(`SerializerTrait::__serialize()`): the copy's property is unset again and its write refused. A `clone` has no record
but keeps the property unset; an unset property is left out of the write, so the column keeps its stored value. Note:
the entity registry keeps the loaded entity for the process, so a
later read in the same process gets the unset property until the registry forgets the row.

## The cipher of new values

| Setting `Common.Encryption.authenticatedColumnValues` (`DBEntity::SETTING_AUTHENTICATED_ENCRYPTED_COLUMN_VALUES`) | Written |
|---|---|
| `true` (default) | AES-256-GCM: `Encrypt::encryptAuthenticated()`, value `Encrypt::AUTHENTICATED_VALUE_PREFIX` (`ddd-gcm1:`) + base64(nonce, tag, ciphertext) |
| `false` | AES-256-CBC as before (`Encrypt::encrypt()`) |

`Encrypt::decrypt()` reads both (`Encrypt::isAuthenticatedValue()` tells them apart; `Encrypt::decryptAuthenticated()`
reads only the new one). The GCM key is derived from the scope key with HKDF-SHA256
(`Encrypt::AUTHENTICATED_KEY_DERIVATION_INFO`), nonce `Encrypt::AUTHENTICATED_NONCE_BYTES`, tag
`Encrypt::AUTHENTICATED_TAG_BYTES`, cipher `Encrypt::AUTHENTICATED_METHOD`. A CBC value that does not decrypt still
reads as an empty string (old data stays loadable); a GCM value that does not decrypt never reads as anything.

- **Rollout:** a release before 4.10.0 reads a GCM value as an EMPTY string, without an error, and a full `update()`
  from such a process writes that empty string back over the real value. Deploy every process of the application
  (web, workers, crons) to 4.10.0 or later together; an application whose processes run mixed releases for a while
  sets `authenticatedColumnValues` to false until all read both. Values are re-encrypted only when written again.
- **Length:** a GCM value is 1 to 25 characters longer than a CBC value of the same text. An encrypted column is
  `VARCHAR(255)` unless the property's type is text-shaped, so it holds at most 155 bytes of plain text under GCM (159
  under CBC); a longer value needs a `TEXT` column (`#[DatabaseColumn(sqlType: …)]`).

Cookies (`EncryptedCookie`) and the holder rows keep `Encrypt::encrypt()` (CBC).

## Keyed fingerprints (find or keep unique an encrypted value)

An encrypted column cannot be searched or indexed. A fingerprint column beside it can:

```php
$account->refreshTokenFingerprint = Encrypt::calculateKeyedFingerprint('ads.refresh-token', $refreshToken);
```

`Encrypt::calculateKeyedFingerprint($context, $data)`: HMAC-SHA256 over `$context . "\0" . $data`, 64 hex
characters. The context (lower case words separated by `.`, `_` or `-`, `Encrypt::FINGERPRINT_CONTEXT_PATTERN`) keeps
fields apart; an invalid one throws `InternalErrorException`.

The key (chosen inside `Encrypt`, never handed out):

| Environment | Key | Refused (`InternalErrorException`) |
|---|---|---|
| `APP_SECURITY_ENCRYPTION_FINGERPRINT_KEY` present (`Encrypt::ENVIRONMENT_FINGERPRINT_KEY`) | that key | empty, blank, shorter than `Encrypt::MIN_FINGERPRINT_KEY_LENGTH` (32) or read as a number or true / false or an unresolved `op://` reference; never falls back to the salt |
| absent | `APP_SECURITY_ENCRYPTION_SCOPE_HASH_SALT` | missing, blank, shorter than `Encrypt::MIN_FINGERPRINT_SALT_LENGTH` (16) or read as a number or true / false or an unresolved `op://` reference |

A value `Config::getEnv()` reads as a number (digits, sign, exponent, decimal point) or as true / false is refused: the reader would change it. An empty variable counts as present (an unresolved secret must not move every fingerprint silently). An application whose hash
salt is too short (it cannot lengthen it: the salt also finds every scope holder through `hashWithSalt()`) sets the
dedicated key; a new application sets it from the start (64 random hex characters), so the salt and the fingerprints
can be rotated apart. Setting, changing or removing the key changes every fingerprint: set it before the first
fingerprint is stored, or recompute the stored ones. Never build an own HMAC with the salt or the key beside it (skill
`ddd-standards`).
