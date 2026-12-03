<?php

namespace App\Console\Commands;

use App\Jobs\SendWebhookJob;
use App\Models\WebhookDelivery;
use Illuminate\Console\Command;

class RetryFailedWebhooksCommand extends Command
{
    protected $signature = 'webhooks:retry-failed
        {--limit=100 : Maximum number of failed webhooks to retry}
        {--max-attempts=10 : Maximum delivery attempts before stopping}
        {--older-than-minutes=2 : Minimum minutes since last attempt}';

    protected $description = 'Re-enqueue failed webhook deliveries that have not exceeded max attempts';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $maxAttempts = max(1, (int) $this->option('max-attempts'));
        $olderThanMinutes = max(0, (int) $this->option('older-than-minutes'));
        $threshold = now()->subMinutes($olderThanMinutes);

        $failedDeliveries = WebhookDelivery::query()
            ->with(['document', 'despatch', 'company'])
            ->where('status', 'failed')
            ->where('attempts', '<', $maxAttempts)
            ->where('updated_at', '<=', $threshold)
            ->whereHas('company', function ($query): void {
                $query->whereNotNull('webhook_url')
                    ->where('webhook_url', '!=', '');
            })
            ->orderBy('updated_at')
            ->limit($limit)
            ->get();

        if ($failedDeliveries->isEmpty()) {
            $this->info('No failed webhooks to retry.');

            return self::SUCCESS;
        }

        $dispatched = 0;
        foreach ($failedDeliveries as $webhook) {
            $target = $webhook->document ?? $webhook->despatch;
            if (! $target) {
                continue;
            }

            $webhook->update([
                'status' => 'pending',
                'attempts' => $webhook->attempts + 1,
            ]);

            SendWebhookJob::dispatch($target, $webhook->event, $webhook->id)->onQueue('webhooks');
            $dispatched++;
        }

        $this->info("Re-enqueued {$dispatched} failed webhook deliveries.");

        return self::SUCCESS;
    }
}
