<?php

namespace App\Console\Commands;

use App\Jobs\ProcessDespatchJob;
use App\Jobs\ProcessDocumentJob;
use App\Jobs\SendDespatchToSunatJob;
use App\Jobs\SendDocumentToSunatJob;
use App\Models\Despatch;
use App\Models\Document;
use Illuminate\Console\Command;

class RetryWaitingDocumentsCommand extends Command
{
    protected $signature = 'documents:retry-waiting {--limit=50 : Maximum number of documents to retry}';

    protected $description = 'Sweep and retry documents and despatches in waiting_sunat, stuck pending, or stuck signed status';

    public function handle(): int
    {
        $limit = (int) $this->option('limit');
        $stuckThreshold = now()->subMinutes(2);

        // 1. Stuck pending documents (not signed yet)
        $pendingDocuments = Document::query()
            ->where('status', 'pending')
            ->where('created_at', '<=', $stuckThreshold)
            ->where('retry_count', '<', 10)
            ->limit($limit)
            ->get();

        // 2. Waiting or stuck signed documents (XML already signed)
        $waitingDocuments = Document::query()
            ->where(function ($query) use ($stuckThreshold): void {
                $query->where(function ($q): void {
                    $q->where('status', 'waiting_sunat')
                        ->where(function ($sub): void {
                            $sub->whereNull('next_retry_at')
                                ->orWhere('next_retry_at', '<=', now());
                        });
                })->orWhere(function ($q) use ($stuckThreshold): void {
                    $q->where('status', 'signed')
                        ->where('updated_at', '<=', $stuckThreshold);
                });
            })
            ->where('retry_count', '<', 10)
            ->limit($limit)
            ->get();

        // 3. Stuck pending despatches
        $pendingDespatches = Despatch::query()
            ->where('status', 'pending')
            ->where('created_at', '<=', $stuckThreshold)
            ->where('retry_count', '<', 10)
            ->limit($limit)
            ->get();

        // 4. Waiting or stuck signed despatches
        $waitingDespatches = Despatch::query()
            ->where(function ($query) use ($stuckThreshold): void {
                $query->where(function ($q): void {
                    $q->where('status', 'waiting_sunat')
                        ->where(function ($sub): void {
                            $sub->whereNull('next_retry_at')
                                ->orWhere('next_retry_at', '<=', now());
                        });
                })->orWhere(function ($q) use ($stuckThreshold): void {
                    $q->where('status', 'signed')
                        ->where('updated_at', '<=', $stuckThreshold);
                });
            })
            ->where('retry_count', '<', 10)
            ->limit($limit)
            ->get();

        if (
            $pendingDocuments->isEmpty()
            && $waitingDocuments->isEmpty()
            && $pendingDespatches->isEmpty()
            && $waitingDespatches->isEmpty()
        ) {
            $this->info('No pending or waiting documents to process.');

            return self::SUCCESS;
        }

        foreach ($pendingDocuments as $document) {
            ProcessDocumentJob::dispatch($document)->onQueue('high');
        }
        foreach ($waitingDocuments as $document) {
            SendDocumentToSunatJob::dispatch($document)->onQueue('sunat');
        }
        foreach ($pendingDespatches as $despatch) {
            ProcessDespatchJob::dispatch($despatch)->onQueue('high');
        }
        foreach ($waitingDespatches as $despatch) {
            SendDespatchToSunatJob::dispatch($despatch)->onQueue('sunat');
        }

        $docTotal = $pendingDocuments->count() + $waitingDocuments->count();
        $despTotal = $pendingDespatches->count() + $waitingDespatches->count();

        if ($docTotal > 0) {
            $this->info("Processed {$docTotal} documents ({$pendingDocuments->count()} pending, {$waitingDocuments->count()} waiting/signed).");
        }
        if ($despTotal > 0) {
            $this->info("Processed {$despTotal} despatches ({$pendingDespatches->count()} pending, {$waitingDespatches->count()} waiting/signed).");
        }

        return self::SUCCESS;
    }
}
