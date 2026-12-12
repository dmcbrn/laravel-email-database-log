<?php

namespace Dmcbrn\LaravelEmailDatabaseLog;

use Dmcbrn\LaravelEmailDatabaseLog\Jobs\DeleteAttachmentFolders;
use Dmcbrn\LaravelEmailDatabaseLog\LaravelEvents\EmailsDeleted;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deletes logged emails: "Delete old emails" (on the page and in the API) and the automatic
 * cleanup (php artisan email-log:prune) both use it, so they delete the same way.
 */
class EmailLogCleaner
{
    //how many emails are deleted at a time
    public const BATCH_SIZE = 500;

    //the columns whose stored data makes up an email's size (the "size" column)
    public const SIZE_COLUMNS = [
        'from', 'to', 'cc', 'bcc', 'subject', 'body', 'headers', 'attachments', 'messageId',
        'mail_driver', 'inline_attachments', 'body_content_type', 'skipped_attachments',
    ];

    /**
     * Delete the emails logged before $before.
     *
     * @param  \DateTimeInterface|string  $before
     * @return int  the number of deleted emails
     */
    public function deleteLoggedBefore($before)
    {
        $deleted = 0;
        EmailLog::select('id', 'messageId', 'attachments')
            ->where('date', '<', $before)
            ->chunkById(self::BATCH_SIZE, function ($emails) use (&$deleted) {
                $deleted += $this->deleteBatch($emails);
            });

        return $deleted;
    }

    /**
     * Delete the oldest emails (in the order they were logged) until the log is no larger than
     * $maxBytes. Works out the sizes that are missing first.
     *
     * @param  int  $maxBytes
     * @return array  ['deleted' => number of deleted emails, 'sizeBefore' => bytes, 'sizeAfter' => bytes]
     */
    public function deleteOldestUntilSize($maxBytes)
    {
        $this->fillInMissingSizes();
        $sizeBefore = $this->totalSize();
        $deleted = 0;
        $deletedBytes = 0;

        if ($sizeBefore > $maxBytes) {
            EmailLog::select('id', 'messageId', 'attachments', 'size')
                ->chunkById(self::BATCH_SIZE, function ($emails) use ($sizeBefore, $maxBytes, &$deleted, &$deletedBytes) {
                    $batch = new Collection();
                    foreach ($emails as $email) {
                        if ($sizeBefore - $deletedBytes <= $maxBytes) {
                            break;
                        }
                        $batch->push($email);
                        $deletedBytes += (int) $email->size;
                    }

                    if ($batch->isNotEmpty()) {
                        $deleted += $this->deleteBatch($batch);
                    }

                    //stop once enough is deleted
                    return $sizeBefore - $deletedBytes > $maxBytes;
                });
        }

        return [
            'deleted' => $deleted,
            'sizeBefore' => $sizeBefore,
            'sizeAfter' => $sizeBefore - $deletedBytes,
        ];
    }

    /**
     * Delete the Mailgun events received before $before. Run it after deleteLoggedBefore($before):
     * an event arrives after its email was logged, so the events still left from before then
     * belong to emails that were never in the log (kept when EMAIL_LOG_MAILGUN_FILTER_UNKNOWN_EMAILS
     * is false). No email delete removes those.
     *
     * @param  \DateTimeInterface|string  $before
     * @return int  the number of deleted events
     */
    public function deleteEventsBefore($before)
    {
        return EmailLogEvent::where('created_at', '<', $before)->delete();
    }

    /**
     * Work out the size of the emails that have none yet: emails logged since the last cleanup,
     * and the ones logged before the "size" column was added. The database counts the bytes,
     * so the bodies are never loaded into PHP.
     *
     * @return void
     */
    public function fillInMissingSizes()
    {
        $size = DB::raw($this->sizeExpression());

        EmailLog::select('id')
            ->whereNull('size')
            ->chunkById(self::BATCH_SIZE, function ($emails) use ($size) {
                EmailLog::whereIn('id', $emails->pluck('id')->all())->update(['size' => $size]);
            });
    }

    /**
     * Whether the "size" column exists, which the size limit needs (added by a migration in 10.4.0).
     *
     * @return bool
     */
    public function hasSizeColumn()
    {
        return (new EmailLog())->getConnection()->getSchemaBuilder()->hasColumn('email_log', 'size');
    }

    /**
     * The size of the log in bytes: the sum of the emails' sizes (emails without a size yet count as 0).
     *
     * @return int
     */
    public function totalSize()
    {
        return (int) EmailLog::sum('size');
    }

    /**
     * Delete one batch of emails, with their events and their attachment folders.
     *
     * @param  \Illuminate\Support\Collection  $emails  with id, messageId and attachments
     * @return int  the number of deleted emails
     */
    private function deleteBatch($emails)
    {
        //one query for the events and one for the emails; Eloquent's model events don't fire for
        //these deletes, the package's EmailsDeleted event does, once per batch
        $ids = $emails->pluck('id')->all();
        //emails logged before the messageId column existed have no message ID
        $messageIds = $emails->pluck('messageId')->filter(function ($messageId) {
            return (string) $messageId !== '';
        })->values()->all();

        if (!empty($messageIds)) {
            EmailLogEvent::whereIn('messageId', $messageIds)->delete();
        }
        $deleted = EmailLog::whereIn('id', $ids)->delete();

        //the attachment folders, named after the message IDs, of the emails that have attachments
        $folders = $emails->filter(function ($email) {
            return (string) $email->messageId !== '' && (string) $email->attachments !== '';
        })->pluck('messageId')->values()->all();
        if (!empty($folders)) {
            $this->deleteAttachmentFolders($folders);
        }

        event(new EmailsDeleted($ids, $messageIds));

        return $deleted;
    }

    /**
     * @param  string[]  $folders
     * @return void
     */
    private function deleteAttachmentFolders(array $folders)
    {
        //immediately by default ("sync"), or on the queue set by EMAIL_LOG_QUEUE_CONNECTION and
        //EMAIL_LOG_QUEUE; the emails are already deleted, so a failure here is only reported
        try {
            $job = (new DeleteAttachmentFolders($folders))
                ->onConnection(config('email_log.queue_connection') ?: 'sync')
                ->onQueue(config('email_log.queue'));
            app(Dispatcher::class)->dispatch($job);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * SQL that adds up the bytes stored in an email's SIZE_COLUMNS.
     *
     * @return string
     */
    private function sizeExpression()
    {
        $connection = (new EmailLog())->getConnection();
        $grammar = $connection->getQueryGrammar();
        $driver = $connection->getDriverName();

        $lengths = array_map(function ($column) use ($grammar, $driver) {
            $column = $grammar->wrap($column);
            switch ($driver) {
                case 'pgsql':
                    $length = "octet_length(cast($column as text))";
                    break;
                case 'sqlite':
                    $length = "length(cast($column as blob))";
                    break;
                case 'sqlsrv':
                    $length = "datalength($column)";
                    break;
                default:
                    //MySQL and MariaDB: length() counts bytes
                    $length = "length($column)";
            }

            return "coalesce($length, 0)";
        }, self::SIZE_COLUMNS);

        return implode(' + ', $lengths);
    }
}
