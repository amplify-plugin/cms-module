<?php

namespace Amplify\System\Cms\Jobs;

use Amplify\System\Cms\Models\Theme;
use Amplify\System\Cms\Services\ThemeUpdateManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class ThemeCheckUpdateJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public Theme $theme;

    public string $logId;

    public function __construct(public int|string $id)
    {
        $this->theme = Theme::findOrFail($this->id);

        $this->theme->is_new = false;
        $this->theme->is_updated = false;

        $this->logId = Str::uuid()->toString();
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("theme-check-update-{$this->id}"))
                ->expireAfter(240)
                ->dontRelease(),
        ];
    }

    public function handle(ThemeUpdateManager $manager): void
    {
        try {

            $this->appendLog([
                'id' => $this->logId,
                'type' => 'update_check',
                'status' => 'processing',
                'requested_at' => now()->toIso8601String(),
                'completed_at' => null,
                'request' => null,
                'response' => null,
                'error' => null,
            ]);

            $result = $manager->check($this->theme);

            $this->theme->update(['update_info' => $result['update_info']]);

            $this->finishLog([
                'status' => 'success',
                'request' => $result['request'],
                'response' => $result['response'],
                'error' => null,
            ]);

        } catch (\Throwable $exception) {

            report($exception);

            $this->theme->update_info = array_merge($this->theme->update_info ?? [], [
                'status' => 'failed',
                'checked_at' => now()->toIso8601String(),
                'error' => get_class($exception). ':'. $exception->getMessage(),
            ]);

            $this->theme->save();

            $this->finishLog([
                'status' => 'failed',
                'error' => get_class($exception). ':'. $exception->getMessage(),
            ]);
        }
    }

    private function appendLog(array $entry): void
    {
        $logs = $this->theme->log ?? [];
        $logs[] = $entry;
        $this->theme->log = $logs;

        $this->theme->save();

        $this->theme->refresh();
    }

    private function finishLog(array $changes): void
    {
        $this->theme->refresh();

        $logs = $this->theme->log ?? [];

        foreach ($logs as &$entry) {
            if (($entry['id'] ?? null) === $this->logId) {
                $entry = array_merge($entry, $changes, [
                    'completed_at' => now()->toIso8601String(),
                ]);
                break;
            }
        }

        unset($entry);

        $this->theme->log = $logs;

        $this->theme->save();
    }
}
