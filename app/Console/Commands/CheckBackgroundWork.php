<?php

namespace App\Console\Commands;

use App\Services\NotificationService;
use App\Support\Heartbeat;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Runs from the scheduler every few minutes and tells the superadmins, in the app, when the queue worker has stopped
 * or jobs have started failing. (The scheduler cannot report on itself: for that, point an uptime monitor at
 * `GET /api/health/background`, which answers 503 when either process has gone quiet.)
 *
 * Each problem is raised once, not every run: the worker alert is raised when it stops and cleared when it is back;
 * the failed-jobs alert is raised again only when the number of failed jobs has grown.
 */
class CheckBackgroundWork extends Command
{
    private const WORKER_ALERTED = 'pms:alert:worker-down';

    private const FAILED_SEEN = 'pms:alert:failed-jobs-seen';

    protected $signature = 'pms:check-background';

    protected $description = 'Tell the superadmins in the app if the queue worker has stopped or jobs are failing';

    public function handle(NotificationService $notifications): int
    {
        $this->checkWorker($notifications);
        $this->checkFailedJobs();

        return self::SUCCESS;
    }

    private function checkWorker(NotificationService $notifications): void
    {
        $alive = Heartbeat::isAlive(Heartbeat::WORKER);
        $alerted = Cache::has(self::WORKER_ALERTED);

        if (! $alive && ! $alerted) {
            Cache::forever(self::WORKER_ALERTED, now()->toIso8601String());
            Log::critical('The queue worker has stopped: emails and push notifications are not being sent. Start `php artisan queue:work`, or check `php artisan pms:status`.');
            $this->tellEveryOrganization($notifications, 'Emails and notifications are delayed', 'We are aware that emails and push notifications are not going out right now and are working on it.');
            $this->warn('Queue worker is down: alert raised.');
        } elseif ($alive && $alerted) {
            Cache::forget(self::WORKER_ALERTED);
            Log::notice('The queue worker is back.');
            $this->tellEveryOrganization($notifications, 'Emails and notifications are back', 'Queued emails and push notifications are being sent again.');
            $this->info('Queue worker is back: alert cleared.');
        }
    }

    /** The worker is shared by every customer, so each one's superadmin hears about it, in terms that mean something to them. */
    private function tellEveryOrganization(NotificationService $notifications, string $title, string $body): void
    {
        app(Tenancy::class)->eachActive(fn () => $notifications->push([
            'kind' => 'system',
            'title' => $title,
            'body' => $body,
            'forRole' => 'superadmin',
        ]));
    }

    private function checkFailedJobs(): void
    {
        $failed = DB::table(config('queue.failed.table', 'failed_jobs'))->count();
        $seen = (int) Cache::get(self::FAILED_SEEN, 0);

        // Remember the count either way, so clearing the failures (queue:flush, pruning) re-arms the alert.
        Cache::forever(self::FAILED_SEEN, $failed);

        // Failed jobs are the platform operator's to deal with (customers cannot retry them), so they go to the log.
        if ($failed > $seen) {
            Log::error("{$failed} background job(s) have failed. See `php artisan queue:failed`; `php artisan queue:retry all` runs them again.");
            $this->warn("{$failed} failed job(s): alert raised.");
        }
    }
}
