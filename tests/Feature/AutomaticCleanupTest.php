<?php

namespace Dmcbrn\LaravelEmailDatabaseLog\Tests\Feature;

use Dmcbrn\LaravelEmailDatabaseLog\EmailLog;
use Dmcbrn\LaravelEmailDatabaseLog\EmailLogCleaner;
use Dmcbrn\LaravelEmailDatabaseLog\EmailLogEvent;
use Dmcbrn\LaravelEmailDatabaseLog\LaravelEvents\EmailsDeleted;
use Dmcbrn\LaravelEmailDatabaseLog\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * The automatic cleanup: php artisan email-log:prune, and its daily run.
 */
class AutomaticCleanupTest extends TestCase
{
    public function test_nothing_is_deleted_without_a_limit()
    {
        $this->setDate($this->sendEmail('Ancient email'), now()->subYears(5));

        $this->artisan('email-log:prune')
            ->expectsOutputToContain('Nothing to do')
            ->assertSuccessful();

        $this->assertSame(1, EmailLog::count());
    }

    public function test_limits_that_are_not_positive_whole_numbers_are_off()
    {
        $this->setDate($this->sendEmail('Ancient email'), now()->subYears(5));

        foreach (['0', '-5', 'abc', '1.5', '', null] as $value) {
            config(['email_log.max_age_days' => $value, 'email_log.max_size_mb' => $value]);

            $this->artisan('email-log:prune')
                ->expectsOutputToContain('Nothing to do')
                ->assertSuccessful();
        }

        $this->assertSame(1, EmailLog::count());
    }

    public function test_emails_older_than_the_maximum_age_are_deleted_with_their_events_and_attachments()
    {
        config(['email_log.max_age_days' => 30]);
        $old = $this->sendEmail('Old email', 'jane@example.com', ['old.txt' => 'old file']);
        $this->setDate($old, now()->subDays(31));
        $this->setDate($this->sendEmail('Recent email'), now()->subDays(29));
        EmailLogEvent::create(['messageId' => $old->messageId, 'event' => 'delivered', 'data' => '{}']);

        $this->artisan('email-log:prune')
            ->expectsOutputToContain('Deleted 1 emails logged more than 30 days ago.')
            ->assertSuccessful();

        $this->assertSame(['Recent email'], EmailLog::pluck('subject')->all());
        $this->assertSame(0, EmailLogEvent::where('messageId', $old->messageId)->count());
        Storage::disk('email_log_attachments')->assertMissing($old->messageId . '/old.txt');
    }

    public function test_events_of_unknown_emails_older_than_the_maximum_age_are_deleted()
    {
        // Kept when EMAIL_LOG_MAILGUN_FILTER_UNKNOWN_EMAILS is false; they have no email in the log.
        config(['email_log.max_age_days' => 30]);
        $old = EmailLogEvent::create(['messageId' => str_repeat('a', 32), 'event' => 'delivered', 'data' => '{}']);
        EmailLogEvent::where('id', $old->id)->update(['created_at' => now()->subDays(31)]);
        $recent = EmailLogEvent::create(['messageId' => str_repeat('b', 32), 'event' => 'delivered', 'data' => '{}']);

        $this->artisan('email-log:prune')->assertSuccessful();

        $this->assertEquals([$recent->id], EmailLogEvent::pluck('id')->all());
    }

    public function test_the_oldest_emails_are_deleted_while_the_log_is_larger_than_the_maximum_size()
    {
        Event::fake([EmailsDeleted::class]);
        config(['email_log.max_size_mb' => 1]);
        // 1200 KB in all: without the oldest email, the log is 800 KB, within 1 MB.
        $oldest = $this->emailOfSize('First', 400 * 1024);
        $this->emailOfSize('Second', 400 * 1024);
        $this->emailOfSize('Third', 400 * 1024);

        $this->artisan('email-log:prune')
            ->expectsOutputToContain('The log was 1.2 MB, larger than 1 MB: deleted 1 of the oldest emails, the log is now 0.8 MB.')
            ->assertSuccessful();

        $this->assertSame(['Second', 'Third'], EmailLog::orderBy('id')->pluck('subject')->all());
        Event::assertDispatched(EmailsDeleted::class, function ($event) use ($oldest) {
            return $event->ids === [$oldest->id];
        });
    }

    public function test_emails_of_any_age_are_kept_while_the_log_fits()
    {
        config(['email_log.max_size_mb' => 1]);
        $this->setDate($this->emailOfSize('Ancient email', 100 * 1024), now()->subYears(10));
        $this->emailOfSize('Recent email', 100 * 1024);

        $this->artisan('email-log:prune')
            ->expectsOutputToContain('The log is 0.2 MB, within 1 MB: nothing to delete.')
            ->assertSuccessful();

        $this->assertSame(2, EmailLog::count());
    }

    public function test_a_large_log_is_reduced_in_batches_oldest_first()
    {
        Event::fake([EmailsDeleted::class]);
        config(['email_log.max_size_mb' => 1]);
        // 1200 emails of 2 KB: 2400 KB. To get down to 1 MB (1024 KB), the oldest 688 go,
        // in two batches (500 and 188), and the newest 512 stay.
        foreach (array_chunk(range(1, 1200), 100) as $numbers) {
            EmailLog::insert(array_map(function ($i) {
                return ['date' => '2025-01-01 10:00:00', 'subject' => "Email {$i}", 'body' => 'Body', 'messageId' => "email{$i}", 'size' => 2048];
            }, $numbers));
        }

        $this->artisan('email-log:prune')->assertSuccessful();

        $this->assertSame(512, EmailLog::count());
        $this->assertSame('email689', EmailLog::orderBy('id')->value('messageId'));
        Event::assertDispatchedTimes(EmailsDeleted::class, 2);
    }

    public function test_with_both_limits_the_age_limit_applies_first_then_the_size_limit()
    {
        config(['email_log.max_age_days' => 30, 'email_log.max_size_mb' => 1]);
        $this->setDate($this->emailOfSize('Too old', 100 * 1024), now()->subDays(31));
        $this->setDate($this->emailOfSize('Older', 600 * 1024), now()->subDays(20));
        $this->emailOfSize('Newest', 600 * 1024);

        $this->artisan('email-log:prune')
            ->expectsOutputToContain('Deleted 1 emails logged more than 30 days ago.')
            ->expectsOutputToContain('deleted 1 of the oldest emails')
            ->assertSuccessful();

        // "Too old" goes because of its age. The other two are 1200 KB, so the older one goes too.
        $this->assertSame(['Newest'], EmailLog::pluck('subject')->all());
    }

    public function test_the_size_limit_leaves_events_of_unknown_emails_alone()
    {
        config(['email_log.max_size_mb' => 1]);
        $event = EmailLogEvent::create(['messageId' => str_repeat('a', 32), 'event' => 'delivered', 'data' => '{}']);
        EmailLogEvent::where('id', $event->id)->update(['created_at' => now()->subYears(5)]);

        $this->artisan('email-log:prune')->assertSuccessful();

        $this->assertSame(1, EmailLogEvent::count());
    }

    public function test_the_cleanup_works_out_the_sizes_that_are_missing()
    {
        // An attachment over 1 KB isn't stored, so skipped_attachments (a JSON column) is filled too.
        config(['email_log.max_size_mb' => 100, 'email_log.max_attachment_size' => 1]);
        // Characters of more than one byte, to check that bytes are counted, not characters.
        $log = $this->sendEmail('Größe ✓', 'jane@example.com', ['notes.txt' => 'some notes', 'large.txt' => str_repeat('x', 2048)]);
        $this->assertNotNull($log->fresh()->skipped_attachments);
        $this->assertNull($log->fresh()->size);

        $this->artisan('email-log:prune')->assertSuccessful();

        $row = DB::table('email_log')->where('id', $log->id)->first();
        $expected = 0;
        foreach (EmailLogCleaner::SIZE_COLUMNS as $column) {
            $expected += strlen((string) $row->{$column});
        }
        $this->assertGreaterThan(strlen('Hello there') + strlen('Größe ✓'), $expected);
        $this->assertSame($expected, (int) $row->size);
    }

    public function test_the_size_limit_asks_for_the_migration_when_the_size_column_is_missing()
    {
        $this->skipOnMySql();
        config(['email_log.max_size_mb' => 1]);
        Schema::table('email_log', function (Blueprint $table) {
            $table->dropColumn('size');
        });

        $this->artisan('email-log:prune')
            ->expectsOutputToContain('EMAIL_LOG_MAX_SIZE_MB needs the new "size" column: run php artisan migrate.')
            ->assertFailed();
    }

    public function test_the_cleanup_runs_daily_at_midnight_when_a_limit_is_set()
    {
        config(['email_log.max_age_days' => 30]);

        $this->assertSame(['0 0 * * *'], $this->cleanupSchedule());
    }

    public function test_the_time_of_the_daily_cleanup_can_be_set()
    {
        config(['email_log.max_size_mb' => 500, 'email_log.prune_time' => '03:30']);

        $this->assertSame(['30 3 * * *'], $this->cleanupSchedule());
    }

    public function test_an_invalid_time_runs_the_cleanup_at_midnight_and_warns()
    {
        config(['email_log.max_size_mb' => 500, 'email_log.prune_time' => '25:00']);

        $this->assertSame(['0 0 * * *'], $this->cleanupSchedule());
        $this->artisan('email-log:prune')
            ->expectsOutputToContain('EMAIL_LOG_PRUNE_TIME "25:00" is not a valid time')
            ->assertSuccessful();
    }

    public function test_the_cleanup_is_not_scheduled_without_a_limit()
    {
        $this->assertSame([], $this->cleanupSchedule());
    }

    /**
     * The cron expressions of the cleanup in the app's schedule, built again with the current settings.
     *
     * @return string[]
     */
    private function cleanupSchedule()
    {
        $this->app->forgetInstance(Schedule::class);
        $schedule = $this->app->make(Schedule::class);

        return collect($schedule->events())
            ->filter(function ($event) {
                return strpos((string) $event->command, 'email-log:prune') !== false;
            })
            ->map(function ($event) {
                return $event->expression;
            })
            ->values()
            ->all();
    }

    private function emailOfSize($subject, $bytes)
    {
        $log = $this->sendEmail($subject);
        EmailLog::where('id', $log->id)->update(['size' => $bytes]);

        return $log;
    }

    private function setDate($log, $date)
    {
        EmailLog::where('id', $log->id)->update(['date' => $date]);

        return $log;
    }
}
