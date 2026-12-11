<?php

namespace App\Console\Commands;

use App\Jobs\SendWebhookJob;
use App\Models\Document;
use App\Services\Greenter\GreenterService;
use App\Services\InternLogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class CheckPendingVoidTicketsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'documents:check-void-tickets {--limit=50 : Maximum number of void tickets to check}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check pending void tickets against SUNAT and finalize document voiding';

    /**
     * Execute the console command.
     */
    public function handle(GreenterService $greenterService): int
    {
        $limit = (int) $this->option('limit');

        $documents = Document::query()
            ->where('status', 'void_pending')
            ->whereNotNull('void_ticket')
            ->with('company')
            ->limit($limit)
            ->get();

        if ($documents->isEmpty()) {
            $this->info('No pending void tickets to check.');

            return self::SUCCESS;
        }

        $resolved = 0;
        foreach ($documents as $document) {
            $company = $document->company;

            try {
                $statusResult = $greenterService->checkTicketStatus($company, (string) $document->void_ticket, (bool) $document->is_production);

                if ($statusResult->isSuccess()) {
                    $cdrResponse = $statusResult->getCdrResponse();
                    $cdrZip = $statusResult->getCdrZip();
                    $cdrCode = $cdrResponse ? trim((string) $cdrResponse->getCode()) : '0';

                    if ($cdrZip) {
                        $document->void_cdr_content = base64_encode($cdrZip);
                        $document->void_cdr_path = null;
                    }

                    if ($cdrCode === '0') {
                        $document->status = 'voided';
                        $document->voided_at = now();
                        $document->void_sunat_code = '0';
                        $document->void_sunat_description = $cdrResponse?->getDescription() ?: 'Baja aceptada por SUNAT.';
                        $document->save();

                        SendWebhookJob::dispatch($document, 'document.voided')->onQueue('webhooks');
                        $resolved++;
                    } else {
                        $document->status = 'accepted';
                        $document->void_sunat_code = $cdrCode;
                        $document->void_sunat_description = $cdrResponse?->getDescription() ?: 'Baja rechazada por SUNAT.';
                        $document->save();

                        InternLogService::log([
                            'level' => 'warning',
                            'channel' => 'voiding',
                            'event' => 'void.rejected',
                            'message' => "Baja rechazada en CDR para {$document->getDocumentNumber()} ({$cdrCode}): {$document->void_sunat_description}",
                            'company_id' => $document->company_id,
                            'document_number' => $document->getDocumentNumber(),
                            'context' => [
                                'ticket' => $document->void_ticket,
                                'void_sunat_code' => $cdrCode,
                                'void_sunat_description' => $document->void_sunat_description,
                            ],
                        ]);

                        SendWebhookJob::dispatch($document, 'document.void_failed')->onQueue('webhooks');
                        $resolved++;
                    }
                } else {
                    $code = (string) $statusResult->getCode();
                    if ($code === '98') {
                        $document->void_sunat_code = '98';
                        $document->void_sunat_description = 'Ticket en proceso de validación en SUNAT.';
                        $document->save();
                    } elseif ($code !== '' && $code !== '0') {
                        $document->status = 'accepted';
                        $document->void_sunat_code = $code;
                        $document->void_sunat_description = $statusResult->getError()?->getMessage() ?? 'Baja rechazada por SUNAT.';
                        $document->save();

                        SendWebhookJob::dispatch($document, 'document.void_failed')->onQueue('webhooks');
                        $resolved++;
                    }
                }
            } catch (Throwable $e) {
                Log::warning("Error verificando ticket de baja {$document->void_ticket} para documento {$document->id}: {$e->getMessage()}");
            }
        }

        $this->info("Checked {$documents->count()} void tickets, {$resolved} resolved.");

        return self::SUCCESS;
    }
}
