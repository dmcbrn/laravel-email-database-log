<?php

namespace Dmcbrn\LaravelEmailDatabaseLog\Console;

use Dmcbrn\LaravelEmailDatabaseLog\EmailLogCleaner;
use Illuminate\Console\Command;

/**
 * The automatic cleanup: deletes the emails that are older than EMAIL_LOG_MAX_AGE_DAYS, then the
 * oldest emails while the log is larger than EMAIL_LOG_MAX_SIZE_MB. The package runs it once a
 * day (at EMAIL_LOG_PRUNE_TIME) when either limit is set; it can also be run by hand.
 */
class PruneEmailLog extends Command
{
    //the time of the daily cleanup when EMAIL_LOG_PRUNE_TIME isn't a valid time
    public const DEFAULT_TIME = '00:00';

    /**
     * @var string
     */
    protected $signature = 'email-log:prune';

    /**
     * @var string
     */
    protected $description = 'Delete logged emails older than EMAIL_LOG_MAX_AGE_DAYS, and the oldest ones while the log is larger than EMAIL_LOG_MAX_SIZE_MB';

    /**
     * @param  \Dmcbrn\LaravelEmailDatabaseLog\EmailLogCleaner  $cleaner
     * @return int
     */
    public function handle(EmailLogCleaner $cleaner)
    {
        $maxAgeDays = self::limit('max_age_days');
        $maxSizeMb = self::limit('max_size_mb');

        if ($maxAgeDays === 0 && $maxSizeMb === 0) {
            $this->info('Nothing to do: neither EMAIL_LOG_MAX_AGE_DAYS nor EMAIL_LOG_MAX_SIZE_MB is set.');

            return self::SUCCESS;
        }

        $time = config('email_log.prune_time');
        if (trim((string) $time) !== '' && !self::isValidTime($time)) {
            $this->warn('EMAIL_LOG_PRUNE_TIME "' . $time . '" is not a valid time such as 03:30, so the daily cleanup runs at midnight.');
        }

        if ($maxAgeDays > 0) {
            $before = now()->subDays($maxAgeDays);
            $deleted = $cleaner->deleteLoggedBefore($before);
            $cleaner->deleteEventsBefore($before);
            $this->info("Deleted {$deleted} emails logged more than {$maxAgeDays} days ago.");
        }

        if ($maxSizeMb > 0) {
            if (!$cleaner->hasSizeColumn()) {
                $this->error('EMAIL_LOG_MAX_SIZE_MB needs the new "size" column: run php artisan migrate.');

                return self::FAILURE;
            }

            $result = $cleaner->deleteOldestUntilSize($maxSizeMb * 1024 * 1024);
            if ($result['deleted'] > 0) {
                $this->info('The log was ' . self::megabytes($result['sizeBefore']) . ', larger than ' . $maxSizeMb . ' MB: deleted '
                    . $result['deleted'] . ' of the oldest emails, the log is now ' . self::megabytes($result['sizeAfter']) . '.');
            } else {
                $this->info('The log is ' . self::megabytes($result['sizeBefore']) . ', within ' . $maxSizeMb . ' MB: nothing to delete.');
            }
        }

        return self::SUCCESS;
    }

    /**
     * Whether at least one limit is set, so the package schedules the daily cleanup.
     *
     * @return bool
     */
    public static function hasLimits()
    {
        return self::limit('max_age_days') > 0 || self::limit('max_size_mb') > 0;
    }

    /**
     * The time of the daily cleanup: EMAIL_LOG_PRUNE_TIME, or midnight if it isn't a valid time.
     *
     * @return string
     */
    public static function time()
    {
        $time = config('email_log.prune_time');

        return self::isValidTime($time) ? trim($time) : self::DEFAULT_TIME;
    }

    /**
     * A limit from the config: a positive whole number, or 0 (off) for anything else.
     *
     * @param  string  $key
     * @return int
     */
    private static function limit($key)
    {
        $value = filter_var(config('email_log.' . $key), FILTER_VALIDATE_INT);

        return $value !== false && $value > 0 ? $value : 0;
    }

    /**
     * @param  mixed  $time
     * @return bool
     */
    private static function isValidTime($time)
    {
        return is_string($time) && preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/', trim($time)) === 1;
    }

    /**
     * @param  int  $bytes
     * @return string
     */
    private static function megabytes($bytes)
    {
        return number_format($bytes / 1024 / 1024, 1) . ' MB';
    }
}
