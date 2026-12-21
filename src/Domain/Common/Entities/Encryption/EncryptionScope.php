<?php

declare(strict_types=1);

namespace DDD\Domain\Common\Entities\Encryption;

use DDD\Domain\Common\Entities\Roles\Role;
use DDD\Domain\Base\Entities\Attributes\RolesRequiredForUpdate;
use DDD\Domain\Base\Entities\ChangeHistory\ChangeHistoryTrait;
use DDD\Domain\Base\Entities\Entity;
use DDD\Domain\Base\Entities\LazyLoad\LazyLoadRepo;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptions;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsTrait;
use DDD\Domain\Base\Repo\DB\Database\DatabaseIndex;
use DDD\Domain\Common\Repo\DB\Encryption\DBEncryptionScope;
use DDD\Domain\Common\Services\EncryptionScopesService;
use DDD\Infrastructure\Exceptions\InternalErrorException;
use DDD\Infrastructure\Exceptions\UnauthorizedException;
use DDD\Infrastructure\Libs\Config;
use DDD\Infrastructure\Libs\Encrypt;
use DDD\Infrastructure\Validation\Constraints\Choice;
use ReflectionClassConstant;
use ReflectionException;

/**
 * @method EncryptionScopes getParent()
 * @property EncryptionScopes $parent
 * @method static EncryptionScopesService getService()
 * @method static DBEncryptionScope getRepoClassInstance(string $repoType = null)
 */
#[LazyLoadRepo(LazyLoadRepo::DB, DBEncryptionScope::class)]
#[QueryOptions]
#[RolesRequiredForUpdate(Role::ADMIN)]
class EncryptionScope extends Entity
{
    use QueryOptionsTrait, ChangeHistoryTrait;

    /** @var string Access to Google Workspace Service Account data */
    public const string SCOPE_INTERNAL_GOOGLE_WORKSPACE_SERVICE_ACCOUNT = 'INTERNAL.GOOGLE_WORKSPACE.SERVICE_ACCOUNT';

    /** @var string Access to Contractor base data */
    public const string SCOPE_INTERNAL_CONTRACTORS_DATA = 'INTERNAL.CONTRACTORS.DATA';

    /** @var string Access to Contractor invoices */
    public const string SCOPE_INTERNAL_CONTRACTORS_INVOICES = 'INTERNAL.CONTRACTORS.INVOICES';

    /** @var string Access to Contractor contracts */
    public const string SCOPE_INTERNAL_CONTRACTORS_CONTRACTS = 'INTERNAL.CONTRACTORS.CONTRACTS';

    /** @var string Access to Contractor remuneration */
    public const string SCOPE_INTERNAL_CONTRACTORS_REMUNERATION = 'INTERNAL.CONTRACTORS.REMUNERATION';

    /**
     * @var string Access to the credentials of the agent's communication channels — the spoken phone key an
     * account authenticates with, and the tokens/logins with which a mailbox or calendar is operated. Unlocked
     * headlessly via `APP_SECURITY_ENCRYPTION_SCOPE_AI_CHANNELS_CREDENTIALS_PASSWORD`
     * ({@see \DDD\Infrastructure\Libs\Encrypt::getEnvironmentPasswordForScope()}), because the inbound webhook
     * and the mailbox worker have no admin cookie to read.
     */
    public const string SCOPE_AI_CHANNELS_CREDENTIALS = 'AI.CHANNELS.CREDENTIALS';

    /** @var string The setting that holds the application's scopes: scope name => description */
    public const string SETTING_SCOPES = 'Common.Encryption.scopes';

    /** @var string What a scope name looks like: upper case words separated by `.`, at most 128 characters */
    public const string SCOPE_NAME_PATTERN = '/^(?=.{1,128}$)[A-Z][A-Z0-9_]*(?:\.[A-Z][A-Z0-9_]*)*$/';

    /** @var string The Scope's name */
    #[DatabaseIndex(indexType: DatabaseIndex::TYPE_UNIQUE)]
    #[Choice(callback: [self::class, 'getScopes'])]
    public string $scope;

    /** @var string The description of the EncryptionScope */
    public string $description;

    /** @var string The main encryption password, encrypted with the master password */
    public string $scopePassword;


    /**
     * Every scope name an encrypted column, a scope row and a holder may use: the SCOPE_* constants of this class (and
     * of an application's subclass) and the scopes the application declares in the setting `Common.Encryption.scopes`.
     *
     * @return string[]
     * @throws InternalErrorException When a declared scope name is not a valid name
     */
    public static function getScopes(): array
    {
        $scopeNames = [];
        foreach (static::getScopeConstantValuesByName() as $scopeName) {
            $scopeNames[$scopeName] = true;
        }
        foreach (array_keys(static::getConfiguredScopeDescriptions()) as $scopeName) {
            $scopeNames[$scopeName] = true;
        }
        return array_map('strval', array_keys($scopeNames));
    }

    /**
     * The description of a scope: the docblock of its constant, else its description in `Common.Encryption.scopes`.
     *
     * @param string $scopeName
     * @return string|null null for an unknown scope
     * @throws InternalErrorException When a declared scope name is not a valid name
     */
    public static function getScopeDescription(string $scopeName): ?string
    {
        if (in_array($scopeName, static::getScopeConstantValuesByName(), true)) {
            return static::getReflectionClass()->getConstantDescriptionForConstantValue($scopeName);
        }
        return static::getConfiguredScopeDescriptions()[$scopeName] ?? null;
    }

    /**
     * The SCOPE_* string constants, by constant name. getConstants(IS_PUBLIC) includes inherited constants (e.g.
     * Entity::IS_ENTITY = true), which must not count as scope names.
     *
     * @return string[]
     */
    protected static function getScopeConstantValuesByName(): array
    {
        $scopeConstants = [];
        foreach (static::getReflectionClass()->getConstants(ReflectionClassConstant::IS_PUBLIC) as $name => $value) {
            if (str_starts_with($name, 'SCOPE_') && is_string($value)) {
                $scopeConstants[$name] = $value;
            }
        }
        return $scopeConstants;
    }

    /**
     * The scopes of the setting `Common.Encryption.scopes`: scope name => description, the application's and the
     * framework default's together (an application description wins). A module cannot ship its own
     * `config/app/Common/Encryption.php` (one config file per path); it names the scope the application declares.
     *
     * @return string[]
     * @throws InternalErrorException When the setting is no map or holds an invalid scope name
     */
    protected static function getConfiguredScopeDescriptions(): array
    {
        // both tiers are read, so a default of the framework's file stays when the application declares its own
        $packageScopes = Config::getPackageValue(self::SETTING_SCOPES) ?? [];
        $applicationScopes = Config::getApplicationValue(self::SETTING_SCOPES) ?? [];
        if (!is_array($packageScopes) || !is_array($applicationScopes)) {
            throw new InternalErrorException('The setting Common.Encryption.scopes must map scope names to descriptions');
        }
        $configuredScopes = array_merge($packageScopes, $applicationScopes);
        $scopeDescriptions = [];
        foreach ($configuredScopes as $scopeName => $description) {
            if (!is_string($scopeName) || !preg_match(self::SCOPE_NAME_PATTERN, $scopeName)) {
                throw new InternalErrorException('Invalid encryption scope name in Common.Encryption.scopes: ' . $scopeName);
            }
            $scopeDescriptions[$scopeName] = is_string($description) ? $description : '';
        }
        return $scopeDescriptions;
    }

    /**
     * Updates the EncryptionScope and encrypts its password using $encryptionPassword
     * @param string $encryptionPassword
     * @return $this|null
     * @throws ReflectionException
     */
    public function updateUsingPassword(string $encryptionPassword): ?static
    {
        $this->scopePassword = Encrypt::encrypt($this->scopePassword, $encryptionPassword);
        $this->description = (string)static::getScopeDescription($this->scope);
        return parent::update();
    }

    /**
     * Sets scopePassword to decrypted version using $decryptionPassword
     * @param string $decryptionPassword
     * @return void
     * @throws UnauthorizedException
     */
    public function decryptScopePassword(string $decryptionPassword): void
    {
        $decryptionPassword = Encrypt::decrypt($this->scopePassword, $decryptionPassword);
        if (!$decryptionPassword) {
            throw new UnauthorizedException('Invalid decryption password');
        }
        $this->scopePassword = $decryptionPassword;
    }
}
