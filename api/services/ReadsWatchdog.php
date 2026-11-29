<?php

declare(strict_types=1);

namespace App\API\Services;

use App\API\Includes\FileLogger;
use Throwable;

/**
 * Wakes the Python ticker when PHP finds a read copy it has stopped refreshing.
 *
 * The ticker that keeps KingsWayReads current is started when Passenger loads
 * the Python app. If the process dies afterwards (shared-hosting process
 * limits, a server restart), nothing starts it again until the Python app is
 * loaded again, and the PHP site seldom calls Python. Read copies then froze on
 * their last refresh.
 *
 * ReadReplicaService::qualifiedRef() already reads the live source view for a
 * stale copy (so pages stay correct); it also calls noteStale(). After the
 * response is sent, at most once every NUDGE_EVERY_SECONDS across all requests,
 * this pings the Python app's /healthz. That request loads the app if Passenger
 * had unloaded it, and the app ensures the ticker on every request
 * (app/routes.py), which restarts a dead or stalled ticker. No cron, nothing
 * shown to users; each nudge is written to the reads journal.
 */
final class ReadsWatchdog
{
    public const NUDGE_EVERY_SECONDS = 120;

    /** @var list<string> */
    private static array $stale = [];
    private static bool $registered = false;

    public static function noteStale(string $projection): void
    {
        if (!in_array($projection, self::$stale, true)) {
            self::$stale[] = $projection;
        }
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        register_shutdown_function([self::class, 'nudgeAfterResponse']);
    }

    /** Shutdown hook: never throws, never delays the response it follows. */
    public static function nudgeAfterResponse(): void
    {
        try {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            if (!self::claimSlot()) {
                return;
            }
            $client = new InterServiceClient();
            if (!$client->isConfigured('python_ai')) {
                FileLogger::write('reads', [
                    'action' => 'ticker_nudge_skipped',
                    'reason' => 'Python service not configured',
                    'stale' => array_slice(self::$stale, 0, 20),
                ], 'warning');
                return;
            }
            $result = $client->get('python_ai', '/healthz', [], 3);
            FileLogger::write('reads', [
                'action' => 'ticker_nudged',
                'stale' => array_slice(self::$stale, 0, 20),
                'http_status' => $result[1] ?? null,
            ], 'warning');
        } catch (Throwable $e) {
            try {
                FileLogger::write('reads', ['action' => 'ticker_nudge_failed', 'error' => $e->getMessage()], 'error');
            } catch (Throwable $ignored) {
                // the journal must never break shutdown
            }
        }
    }

    /** One nudge per NUDGE_EVERY_SECONDS for the whole site (a stamp file + lock). */
    private static function claimSlot(): bool
    {
        $dir = FileLogger::rootDir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $path = $dir . '/reads_watchdog.stamp';
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            return false;
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $last = (int) trim((string) stream_get_contents($handle));
            if ($last > 0 && time() - $last < self::NUDGE_EVERY_SECONDS) {
                return false;
            }
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) time());
            fflush($handle);
            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @internal tests */
    public static function resetForTests(): void
    {
        self::$stale = [];
        self::$registered = false;
    }
}
