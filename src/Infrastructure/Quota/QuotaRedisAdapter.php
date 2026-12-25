<?php
declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

use Predis\ClientInterface;
use Predis\CommunicationException;
use Predis\Connection\Replication\ReplicationInterface;
use Predis\PredisException;
use Predis\Response\ErrorInterface;
use Predis\Response\ServerException;
use Predis\Response\Status;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;
use Closure;
use DomainException;
use ErrorException;
use Redis;
use RedisException;
use RuntimeException;
use Throwable;

/**
 * The Symfony Redis adapter of the quota's own connection ({@see QuotaRedisCache}, {@see QuotaRedisSentinelCache}):
 * same keys, same value format, same TTLs as the {@see RedisAdapter} of the cache group, so a limiter state written by
 * either one is read by the other. What differs is that a failure is never a cache miss: every reply is checked and
 * a failure is thrown by {@see self::getItem()}, {@see self::saveItemOrThrow()} and {@see self::deleteItemOrThrow()}
 * — Symfony's adapter logs a failed read and answers a miss, which a rate limiter would then overwrite with a fresh
 * state.
 *
 * - Thrown as {@see QuotaStoreUnavailableException}: no connection, a broken connection, a timeout.
 * - Thrown as {@see QuotaLimiterFailureException}: an error reply, a reply of the wrong shape, stored bytes that are
 *   empty or cannot be decoded (a missing key is a miss, and so is a key of another Redis type: MGET answers nil for
 *   it), a value that cannot be encoded, a write not acknowledged.
 * - Thrown unchanged: anything else (a programming or configuration error, also of a custom marshaller).
 *
 * Reads, writes and deletes go through the client this adapter was given, one command each (no pipeline, no second
 * attempt after a failure). On Sentinel the master is resolved before each command, so every command goes to the
 * master and a failed discovery is told apart from a failed command.
 */
class QuotaRedisAdapter extends RedisAdapter {
    /** The failure of the current read, write or delete, thrown once Symfony's adapter has returned */
    protected ?Throwable $pendingFailure = null;

    /** The next {@see self::getItem()} answers an empty item without reading the store */
    protected bool $skipFetchForNextItem = false;

    protected MarshallerInterface $quotaMarshaller;

    /**
     * @param Redis|ClientInterface $quotaRedisClient The quota's own client (phpredis or Predis)
     * @param string $namespace The namespace of the cache group
     * @param int $defaultLifetime The default TTL of the cache group
     * @param MarshallerInterface|null $marshaller The marshaller of the cache group (null: Symfony's default)
     * @param string $quotaCacheGroup The cache group, for the failures
     */
    public function __construct(
        protected Redis|ClientInterface $quotaRedisClient,
        string $namespace,
        int $defaultLifetime,
        ?MarshallerInterface $marshaller,
        protected string $quotaCacheGroup,
    ) {
        $this->quotaMarshaller = $marshaller ?? new DefaultMarshaller();
        parent::__construct($quotaRedisClient, $namespace, $defaultLifetime, $this->quotaMarshaller);
    }

    /**
     * The item stored under $key; a missing key is a miss.
     *
     * @throws QuotaStoreFailureException When the store could not be read or the stored bytes cannot be decoded
     */
    public function getItem(mixed $key): CacheItem {
        $this->pendingFailure = null;
        try {
            $cacheItem = parent::getItem($key);
        } finally {
            $this->skipFetchForNextItem = false;
        }
        $this->throwPendingFailure();
        return $cacheItem;
    }

    /** The cache group of the store, for the failures */
    public function getQuotaCacheGroup(): string {
        return $this->quotaCacheGroup;
    }

    /** An empty item for $key, without reading the store (its value is about to be written whole) */
    public function getItemWithoutFetching(string $key): CacheItem {
        $this->skipFetchForNextItem = true;
        return $this->getItem($key);
    }

    /**
     * Writes the item.
     *
     * @throws QuotaStoreFailureException When the store did not acknowledge the write
     */
    public function saveItemOrThrow(CacheItem $cacheItem): void {
        $this->pendingFailure = null;
        $saved = parent::save($cacheItem);
        $this->throwPendingFailure();
        if (!$saved) {
            throw new QuotaLimiterFailureException(
                $this->quotaCacheGroup,
                QuotaStoreFailureException::OPERATION_WRITE_STATE,
                QuotaStoreFailureException::REASON_UNEXPECTED_REPLY
            );
        }
    }

    /**
     * Deletes the item; a missing key is no failure.
     *
     * @throws QuotaStoreFailureException When the store did not answer the delete
     */
    public function deleteItemOrThrow(string $key): void {
        $this->pendingFailure = null;
        $deleted = parent::deleteItem($key);
        $this->throwPendingFailure();
        if (!$deleted) {
            throw new QuotaLimiterFailureException(
                $this->quotaCacheGroup,
                QuotaStoreFailureException::OPERATION_DELETE_STATE,
                QuotaStoreFailureException::REASON_UNEXPECTED_REPLY
            );
        }
    }

    /**
     * Runs a Lua script that answers an integer (the counter script of {@see \DDD\Infrastructure\Cache\RedisAtomicCounterTrait}).
     *
     * @param string $script The Lua script
     * @param string[] $keys KEYS of the script
     * @param string[] $arguments ARGV of the script
     * @param string $operation One of the `QuotaStoreFailureException::OPERATION_*` constants
     * @return int The script's reply
     * @throws QuotaStoreFailureException When the script was not run or did not answer an integer;
     *     `countMayHaveBeenApplied` is false only when the connection failed before the script was sent (an error
     *     raised by a later command of a script leaves the earlier ones applied)
     */
    public function evaluateIntegerScript(string $script, array $keys, array $arguments, string $operation): int {
        $reply = $this->sendCommand(
            $operation,
            static fn (Redis|ClientInterface $quotaRedisClient): mixed => $quotaRedisClient instanceof ClientInterface
                ? $quotaRedisClient->eval($script, count($keys), ...$keys, ...$arguments)
                : $quotaRedisClient->eval($script, [...$keys, ...$arguments], count($keys))
        );
        if (!is_int($reply)) {
            throw $this->createReplyFailure($reply, $operation);
        }
        return $reply;
    }

    protected function doFetch(array $ids): iterable {
        if ($this->skipFetchForNextItem || $ids === []) {
            return [];
        }
        try {
            return $this->fetchDecodedValues($ids);
        } catch (Throwable $failure) {
            // Symfony's getItem() turns any exception into a miss: kept and thrown by self::getItem()
            $this->pendingFailure = $failure;
            return [];
        }
    }

    protected function doSave(array $values, int $lifetime): array|bool {
        // one attempt only: Symfony's adapter retries a failed batch item by item
        if ($this->pendingFailure !== null) {
            return array_keys($values);
        }
        try {
            $this->writeValues($values, $lifetime);
            return true;
        } catch (Throwable $failure) {
            $this->pendingFailure = $failure;
            return array_keys($values);
        }
    }

    protected function doDelete(array $ids): bool {
        // one attempt only: Symfony's adapter retries a failed batch item by item
        if ($this->pendingFailure !== null) {
            return false;
        }
        if ($ids === []) {
            return true;
        }
        try {
            $reply = $this->sendCommand(
                QuotaStoreFailureException::OPERATION_DELETE_STATE,
                static fn (Redis|ClientInterface $quotaRedisClient): mixed => $quotaRedisClient->del(array_values($ids))
            );
            if (!is_int($reply)) {
                throw $this->createReplyFailure($reply, QuotaStoreFailureException::OPERATION_DELETE_STATE);
            }
            return true;
        } catch (Throwable $failure) {
            $this->pendingFailure = $failure;
            return false;
        }
    }

    /**
     * One MGET; missing keys (Predis: null, phpredis: false) are left out.
     *
     * @param string[] $ids
     * @return array Decoded values by id
     * @throws Throwable
     */
    protected function fetchDecodedValues(array $ids): array {
        $storedValues = $this->sendCommand(
            QuotaStoreFailureException::OPERATION_READ_STATE,
            static fn (Redis|ClientInterface $quotaRedisClient): mixed => $quotaRedisClient->mget(array_values($ids))
        );
        if (!is_array($storedValues) || count($storedValues) !== count($ids)) {
            throw $this->createReplyFailure($storedValues, QuotaStoreFailureException::OPERATION_READ_STATE);
        }
        $decodedValuesById = [];
        foreach (array_combine(array_values($ids), array_values($storedValues)) as $id => $storedValue) {
            if ($storedValue === null || $storedValue === false) {
                continue;
            }
            if (!is_string($storedValue) || $storedValue === '') {
                throw $this->createInvalidStoredValueFailure();
            }
            try {
                $decodedValuesById[$id] = $this->callTurningPhpWarningsIntoExceptions(
                    fn (): mixed => $this->quotaMarshaller->unmarshall($storedValue)
                );
            } catch (DomainException|ErrorException) {
                // what Symfony's marshallers throw for bytes they cannot decode, and a PHP warning of the decoder
                throw $this->createInvalidStoredValueFailure();
            } catch (RuntimeException $unmarshallFailure) {
                // Symfony's own marshaller also throws it for bytes that are no PHP serialization (it takes them
                // for igbinary); a custom marshaller's RuntimeException is its own error
                if (!$this->isSymfonyDefaultMarshaller()) {
                    throw $unmarshallFailure;
                }
                throw $this->createInvalidStoredValueFailure();
            }
        }
        return $decodedValuesById;
    }

    /** Whether the values are decoded by Symfony's own marshaller, whose exceptions for bad bytes are known */
    protected function isSymfonyDefaultMarshaller(): bool {
        return $this->quotaMarshaller::class === DefaultMarshaller::class;
    }

    /**
     * SET or SETEX per value, each acknowledged.
     *
     * @param array $values Values by id
     * @param int $lifetime TTL in seconds, 0 = none
     * @throws Throwable
     */
    protected function writeValues(array $values, int $lifetime): void {
        $unencodableIds = [];
        try {
            $encodedValuesById = $this->callTurningPhpWarningsIntoExceptions(
                function () use ($values, &$unencodableIds): array {
                    return $this->quotaMarshaller->marshall($values, $unencodableIds);
                }
            );
        } catch (ErrorException) {
            $unencodableIds = array_keys($values);
        }
        if ($unencodableIds !== []) {
            throw new QuotaLimiterFailureException(
                $this->quotaCacheGroup,
                QuotaStoreFailureException::OPERATION_WRITE_STATE,
                QuotaStoreFailureException::REASON_UNENCODABLE_VALUE
            );
        }
        foreach ($encodedValuesById as $id => $encodedValue) {
            $reply = $this->sendCommand(
                QuotaStoreFailureException::OPERATION_WRITE_STATE,
                static fn (Redis|ClientInterface $quotaRedisClient): mixed => $lifetime > 0
                    ? $quotaRedisClient->setex((string)$id, $lifetime, $encodedValue)
                    : $quotaRedisClient->set((string)$id, $encodedValue)
            );
            if ($reply !== true && !($reply instanceof Status && $reply->getPayload() === 'OK')) {
                throw $this->createReplyFailure($reply, QuotaStoreFailureException::OPERATION_WRITE_STATE);
            }
        }
    }

    /**
     * Opens the connection, then sends one command on it.
     *
     * @param string $operation One of the `QuotaStoreFailureException::OPERATION_*` constants
     * @param Closure $command Receives the client, returns the reply
     * @return mixed The reply
     * @throws QuotaStoreFailureException For a failed connection, a broken connection, a timeout, an error reply
     *     thrown by the client
     * @throws Throwable Any other exception of the client, unchanged
     */
    protected function sendCommand(string $operation, Closure $command): mixed {
        $this->connectBeforeCommand($operation);
        try {
            return $command($this->quotaRedisClient);
        } catch (Throwable $driverFailure) {
            throw $this->createFailureFromDriverException($driverFailure, $operation) ?? $driverFailure;
        }
    }

    /**
     * Opens the connection before a command is sent, so a failure here is known to leave the store unchanged: Predis
     * connects on its first command, on Sentinel after asking the Sentinels for the master. phpredis connected when
     * the client was created.
     *
     * @throws QuotaStoreUnavailableException When no connection to the (master) server could be opened
     */
    protected function connectBeforeCommand(string $operation): void {
        if (!$this->quotaRedisClient instanceof ClientInterface) {
            return;
        }
        try {
            $connection = $this->quotaRedisClient->getConnection();
            if ($connection instanceof ReplicationInterface) {
                $connection->switchToMaster();
            } else {
                $connection->connect();
            }
        } catch (PredisException $connectFailure) {
            // a refused or timed-out connection, no Sentinel reachable, or no master known to them
            throw new QuotaStoreUnavailableException(
                $this->quotaCacheGroup,
                $operation,
                QuotaStoreFailureException::REASON_CONNECTION_FAILED,
                QuotaStoreFailureException::getShortClassName($connectFailure),
                false
            );
        }
    }

    /**
     * The quota failure a client exception stands for: an error reply concerns the limiter, a broken connection or a
     * timeout the connection. null for any other exception (a programming or configuration error).
     *
     * @param Throwable $driverFailure The exception the client threw
     * @param string $operation One of the `QuotaStoreFailureException::OPERATION_*` constants
     * @return QuotaStoreFailureException|null
     */
    protected function createFailureFromDriverException(
        Throwable $driverFailure,
        string $operation,
    ): ?QuotaStoreFailureException {
        $driverFailureClass = QuotaStoreFailureException::getShortClassName($driverFailure);
        if ($driverFailure instanceof ServerException || $this->isPhpRedisErrorReply($driverFailure)) {
            return new QuotaLimiterFailureException(
                $this->quotaCacheGroup,
                $operation,
                QuotaStoreFailureException::REASON_ERROR_REPLY,
                $driverFailureClass
            );
        }
        if ($driverFailure instanceof CommunicationException || $driverFailure instanceof RedisException) {
            return new QuotaStoreUnavailableException(
                $this->quotaCacheGroup,
                $operation,
                QuotaStoreFailureException::REASON_NO_REPLY,
                $driverFailureClass
            );
        }
        return null;
    }

    /**
     * Whether phpredis threw for an error reply. It answers some error replies (ERR, WRONGTYPE) with false and throws
     * others (NOPERM, OOM, READONLY, LOADING) as the {@see RedisException} it also throws for a broken connection; only
     * an error reply leaves the server's text as the client's last error.
     */
    protected function isPhpRedisErrorReply(Throwable $driverFailure): bool {
        if (!$driverFailure instanceof RedisException || !$this->quotaRedisClient instanceof Redis) {
            return false;
        }
        $isErrorReply = is_string($this->quotaRedisClient->getLastError());
        $this->quotaRedisClient->clearLastError();
        return $isErrorReply;
    }

    /** An error reply (phpredis: false, Predis: an error response) or a reply of the wrong shape */
    protected function createReplyFailure(mixed $reply, string $operation): QuotaLimiterFailureException {
        $isErrorReply = $reply === false || $reply instanceof ErrorInterface;
        if ($isErrorReply && $this->quotaRedisClient instanceof Redis) {
            $this->quotaRedisClient->clearLastError();
        }
        return new QuotaLimiterFailureException(
            $this->quotaCacheGroup,
            $operation,
            $isErrorReply
                ? QuotaStoreFailureException::REASON_ERROR_REPLY
                : QuotaStoreFailureException::REASON_UNEXPECTED_REPLY
        );
    }

    protected function createInvalidStoredValueFailure(): QuotaLimiterFailureException {
        return new QuotaLimiterFailureException(
            $this->quotaCacheGroup,
            QuotaStoreFailureException::OPERATION_READ_STATE,
            QuotaStoreFailureException::REASON_INVALID_STORED_VALUE
        );
    }

    /**
     * Runs $operation with PHP warnings and notices thrown as {@see ErrorException} instead of written to the log: a
     * stored value that cannot be decoded would otherwise log one warning per request.
     *
     * @param Closure $operation
     * @return mixed What $operation returns
     * @throws ErrorException For a warning or notice raised by $operation
     */
    protected function callTurningPhpWarningsIntoExceptions(Closure $operation): mixed {
        set_error_handler(static function (int $errorLevel, string $errorMessage, string $errorFile, int $errorLine): bool {
            throw new ErrorException($errorMessage, 0, $errorLevel, $errorFile, $errorLine);
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /** Throws the failure kept by doFetch(), doSave() or doDelete(), once */
    protected function throwPendingFailure(): void {
        $pendingFailure = $this->pendingFailure;
        $this->pendingFailure = null;
        if ($pendingFailure !== null) {
            throw $pendingFailure;
        }
    }
}
