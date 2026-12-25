<?php
declare(strict_types=1);

namespace DDD\Infrastructure\Quota;

use DDD\Infrastructure\Libs\Config;

/**
 * The time limits of the quota's own Redis connection (`Common.Quota.connectTimeoutSeconds` and
 * `Common.Quota.readTimeoutSeconds`). They apply to that connection only: the cache groups keep their own connections
 * and defaults. A value that is missing, not a number, zero, negative or infinite (which a Redis client reads as "wait
 * forever") becomes {@see self::DEFAULT_TIMEOUT_SECONDS}.
 *
 * One limit bounds one step (opening a connection, one reply), not a whole request: a Sentinel group asks its
 * Sentinels one after another, so its discovery may take one connect and one read timeout per Sentinel. In a long-lived
 * process an attempt on a connection used before may wait for it and then for a new one.
 */
readonly class QuotaStoreTimeouts {
    public const float DEFAULT_TIMEOUT_SECONDS = 2.0;

    public const string SETTING_CONNECT_TIMEOUT_SECONDS = 'Common.Quota.connectTimeoutSeconds';

    public const string SETTING_READ_TIMEOUT_SECONDS = 'Common.Quota.readTimeoutSeconds';

    public function __construct(
        public float $connectTimeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        public float $readTimeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ) {
    }

    /** The limits from `Common.Quota`, each invalid or unbounded value replaced by the default */
    public static function fromSettings(): static {
        return new static(
            static::toBoundedSeconds(Config::getSetting(self::SETTING_CONNECT_TIMEOUT_SECONDS)),
            static::toBoundedSeconds(Config::getSetting(self::SETTING_READ_TIMEOUT_SECONDS)),
        );
    }

    /**
     * @param mixed $settingValue A configured number of seconds
     * @return float The value when it is a finite number above zero, else {@see self::DEFAULT_TIMEOUT_SECONDS}
     */
    protected static function toBoundedSeconds(mixed $settingValue): float {
        if ((!is_int($settingValue) && !is_float($settingValue) && !is_string($settingValue)) || !is_numeric($settingValue)) {
            return self::DEFAULT_TIMEOUT_SECONDS;
        }
        $seconds = (float)$settingValue;
        return is_finite($seconds) && $seconds > 0.0 ? $seconds : self::DEFAULT_TIMEOUT_SECONDS;
    }
}
