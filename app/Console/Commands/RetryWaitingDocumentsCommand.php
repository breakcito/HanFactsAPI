<?php

namespace App\Console\Commands;

use App\Jobs\ProcessDespatchJob;
use App\Jobs\ProcessDocumentJob;
use App\Jobs\SendDespatchToSunatJob;
use App\Jobs\SendDocumentToSunatJob;
use App\Jobs\SendWebhookJob;
use App\Models\Despatch;
use App\Models\Document;
use App\Services\InternLogService;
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

        // 5. Exhausted waiting documents & despatches (retry_count >= 10)
        $exhaustedDocuments = Document::query()
            ->where('status', 'waiting_sunat')
            ->where('retry_count', '>=', 10)
            ->limit($limit)
            ->get();

        $exhaustedDespatches = Despatch::query()
            ->where('status', 'waiting_sunat')
            ->where('retry_count', '>=', 10)
            ->limit($limit)
            ->get();

        if (
            $pendingDocuments->isEmpty()
            && $waitingDocuments->isEmpty()
            && $pendingDespatches->isEmpty()
            && $waitingDespatches->isEmpty()
            && $exhaustedDocuments->isEmpty()
            && $exhaustedDespatches->isEmpty()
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

        foreach ($exhaustedDocuments as $document) {
            $lastDesc = trim((string) $document->sunat_description);
            $description = 'Se agotaron los reintentos automáticos hacia SUNAT (10 intentos).'
                .($lastDesc !== '' ? " Último error: {$lastDesc}" : '');
            $document->update([
                'status' => 'failed',
                'sunat_description' => $description,
            ]);
            SendWebhookJob::dispatch($document, 'document.failed')->onQueue('webhooks');

            InternLogService::log([
                'level' => 'error',
                'channel' => 'sunat',
                'event' => 'document.retries_exhausted',
                'message' => "Comprobante {$document->getDocumentNumber()} marcado como failed tras agotar reintentos.",
                'company_id' => $document->company_id,
                'document_number' => $document->getDocumentNumber(),
                'context' => [
                    'retry_count' => $document->retry_count,
                    'sunat_description' => $description,
                ],
            ]);
        }

        foreach ($exhaustedDespatches as $despatch) {
            $lastDesc = trim((string) $despatch->sunat_description);
            $description = 'Se agotaron los reintentos automáticos hacia SUNAT (10 intentos).'
                .($lastDesc !== '' ? " Último error: {$lastDesc}" : '');
            $despatch->update([
                'status' => 'failed',
                'sunat_description' => $description,
            ]);
            SendWebhookJob::dispatch($despatch, 'despatch.failed')->onQueue('webhooks');

            InternLogService::log([
                'level' => 'error',
                'channel' => 'sunat',
                'event' => 'despatch.retries_exhausted',
                'message' => "Guía {$despatch->getDocumentNumber()} marcada como failed tras agotar reintentos.",
                'company_id' => $despatch->company_id,
                'document_number' => $despatch->getDocumentNumber(),
                'context' => [
                    'retry_count' => $despatch->retry_count,
                    'sunat_description' => $description,
                ],
            ]);
        }

        $docTotal = $pendingDocuments->count() + $waitingDocuments->count();
        $despTotal = $pendingDespatches->count() + $waitingDespatches->count();

        if ($docTotal > 0) {
            $this->info("Processed {$docTotal} documents ({$pendingDocuments->count()} pending, {$waitingDocuments->count()} waiting/signed).");
        }
        if ($despTotal > 0) {
            $this->info("Processed {$despTotal} despatches ({$pendingDespatches->count()} pending, {$waitingDespatches->count()} waiting/signed).");
        }
        if ($exhaustedDocuments->isNotEmpty() || $exhaustedDespatches->isNotEmpty()) {
            $this->warn("Marked {$exhaustedDocuments->count()} documents and {$exhaustedDespatches->count()} despatches as failed after max retries.");
        }

        return self::SUCCESS;
    }
}
