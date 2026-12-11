<?php

namespace App\Jobs;

use App\Models\Document;
use App\Services\Greenter\GreenterService;
use App\Services\InternLogService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

class VoidDocumentJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public Document $document,
        public string $reason
    ) {
        $this->onQueue('sunat');
    }

    public function handle(GreenterService $greenterService): void
    {
        $this->document->loadMissing('company');
        $company = $this->document->company;

        // Daily correlative for voiding: compute separately for RA (01 / F*) vs RC (03 / B*) in America/Lima
        $isFacturaGroup = $this->document->type_code === '01'
            || str_starts_with(strtoupper((string) $this->document->series), 'F');
        $prefix = $isFacturaGroup ? 'RA' : 'RC';
        $limaDate = now('America/Lima')->format('Ymd');

        $correlative = 1;
        $voiding = Cache::lock("void_correlative:{$company->id}:{$prefix}:{$limaDate}", 10)
            ->block(5, function () use ($company, $prefix, $limaDate, $greenterService, &$correlative): array {
                $correlative = $this->resolveNextVoidCorrelative($company->id, $prefix, $limaDate);

                $voiding = $greenterService->sendVoiding($this->document, $this->reason, $correlative);

                $this->document->void_reason = $this->reason;
                $this->document->void_xml_content = $voiding['xml'];
                $this->document->void_xml_path = null;
                $this->document->save();

                return $voiding;
            });

        $result = $voiding['result'];

        if (! $result->isSuccess()) {
            // Keep document accepted so the company can retry voiding; record error in void fields
            $this->document->status = 'accepted';
            $this->document->void_sunat_code = $result->getError()?->getCode() ?? 'ERROR';
            $this->document->void_sunat_description = $result->getError()?->getMessage() ?? 'Error al comunicar baja a SUNAT.';
            $this->document->save();

            InternLogService::log([
                'level' => 'warning',
                'channel' => 'voiding',
                'event' => 'void.send_failed',
                'message' => "Fallo al comunicar baja de {$this->document->getDocumentNumber()}: {$this->document->void_sunat_description}",
                'company_id' => $this->document->company_id,
                'document_number' => $this->document->getDocumentNumber(),
                'context' => [
                    'correlative' => $correlative,
                    'void_sunat_code' => $this->document->void_sunat_code,
                    'void_sunat_description' => $this->document->void_sunat_description,
                ],
            ]);

            SendWebhookJob::dispatch($this->document, 'document.void_failed')->onQueue('webhooks');

            return;
        }

        $ticket = $result->getTicket();
        $this->document->void_ticket = $ticket;
        $this->document->status = 'void_pending';
        $this->document->save();

        InternLogService::log([
            'level' => 'info',
            'channel' => 'voiding',
            'event' => 'void.submitted',
            'message' => "Baja enviada para {$this->document->getDocumentNumber()}, ticket {$ticket}.",
            'company_id' => $this->document->company_id,
            'document_number' => $this->document->getDocumentNumber(),
            'context' => [
                'ticket' => $ticket,
                'correlative' => $correlative,
            ],
        ]);

        // Check ticket status immediately
        try {
            $statusResult = ($this->document->is_production === $company->is_production)
                ? $greenterService->checkTicketStatus($company, $ticket)
                : $greenterService->checkTicketStatus($company, $ticket, $this->document->is_production);

            if ($statusResult->isSuccess()) {
                $cdrResponse = $statusResult->getCdrResponse();
                $cdrZip = $statusResult->getCdrZip();
                $cdrCode = $cdrResponse ? trim((string) $cdrResponse->getCode()) : '0';

                if ($cdrZip) {
                    $this->document->void_cdr_content = base64_encode($cdrZip);
                    $this->document->void_cdr_path = null;
                }

                if ($cdrCode === '0') {
                    $this->document->status = 'voided';
                    $this->document->voided_at = now();
                    $this->document->void_sunat_code = '0';
                    $this->document->void_sunat_description = $cdrResponse?->getDescription() ?: 'Baja aceptada por SUNAT.';
                    $this->document->save();

                    InternLogService::log([
                        'level' => 'info',
                        'channel' => 'voiding',
                        'event' => 'void.accepted',
                        'message' => "Baja aceptada para {$this->document->getDocumentNumber()}.",
                        'company_id' => $this->document->company_id,
                        'document_number' => $this->document->getDocumentNumber(),
                        'context' => [
                            'ticket' => $ticket,
                            'void_sunat_code' => $this->document->void_sunat_code,
                            'void_sunat_description' => $this->document->void_sunat_description,
                        ],
                    ]);

                    SendWebhookJob::dispatch($this->document, 'document.voided')->onQueue('webhooks');
                } else {
                    $this->document->status = 'accepted';
                    $this->document->void_sunat_code = $cdrCode;
                    $this->document->void_sunat_description = $cdrResponse?->getDescription() ?: 'Baja rechazada por SUNAT.';
                    $this->document->save();

                    InternLogService::log([
                        'level' => 'warning',
                        'channel' => 'voiding',
                        'event' => 'void.rejected',
                        'message' => "Baja rechazada en CDR para {$this->document->getDocumentNumber()} ({$cdrCode}): {$this->document->void_sunat_description}",
                        'company_id' => $this->document->company_id,
                        'document_number' => $this->document->getDocumentNumber(),
                        'context' => [
                            'ticket' => $ticket,
                            'void_sunat_code' => $cdrCode,
                            'void_sunat_description' => $this->document->void_sunat_description,
                        ],
                    ]);

                    SendWebhookJob::dispatch($this->document, 'document.void_failed')->onQueue('webhooks');
                }
            } else {
                $this->document->void_sunat_code = $statusResult->getCode();
                $this->document->void_sunat_description = $statusResult->getError()?->getMessage();
                $this->document->save();

                InternLogService::log([
                    'level' => 'warning',
                    'channel' => 'voiding',
                    'event' => 'void.pending',
                    'message' => "Ticket de baja {$ticket} pendiente/error para {$this->document->getDocumentNumber()}.",
                    'company_id' => $this->document->company_id,
                    'document_number' => $this->document->getDocumentNumber(),
                    'context' => [
                        'ticket' => $ticket,
                        'void_sunat_code' => $this->document->void_sunat_code,
                        'void_sunat_description' => $this->document->void_sunat_description,
                    ],
                ]);
            }
        } catch (Throwable $e) {
            $this->document->void_sunat_description = 'Ticket generado: '.$ticket.'. Error al consultar: '.$e->getMessage();
            $this->document->save();

            InternLogService::log([
                'level' => 'warning',
                'channel' => 'voiding',
                'event' => 'void.check_exception',
                'message' => "Error consultando ticket de baja {$ticket}: {$e->getMessage()}",
                'company_id' => $this->document->company_id,
                'document_number' => $this->document->getDocumentNumber(),
                'context' => [
                    'ticket' => $ticket,
                    'exception' => $e,
                ],
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->document->update([
            'status' => 'accepted',
            'void_sunat_description' => $exception?->getMessage() ?? 'Error al procesar la anulación.',
        ]);

        InternLogService::log([
            'level' => 'error',
            'channel' => 'voiding',
            'event' => 'void.job_failed',
            'message' => $exception?->getMessage() ?? 'Error al procesar la anulación.',
            'company_id' => $this->document->company_id,
            'document_number' => $this->document->getDocumentNumber(),
            'context' => [
                'exception' => $exception,
            ],
        ]);
    }

    private function resolveNextVoidCorrelative(string $companyId, string $prefix, string $limaDate): int
    {
        $pattern = '/<(?:cbc:)?ID>'.preg_quote($prefix, '/').'-'.preg_quote($limaDate, '/').'-(\d+)<\/(?:cbc:)?ID>/';
        $maxCorrelative = 0;

        $existingXmls = Document::where('company_id', $companyId)
            ->where('id', '!=', $this->document->id)
            ->whereNotNull('void_xml_content')
            ->where('void_xml_content', 'like', "%{$prefix}-{$limaDate}-%")
            ->pluck('void_xml_content');

        foreach ($existingXmls as $xml) {
            if (is_string($xml) && preg_match_all($pattern, $xml, $matches)) {
                foreach ($matches[1] as $numStr) {
                    $num = (int) $numStr;
                    if ($num > $maxCorrelative) {
                        $maxCorrelative = $num;
                    }
                }
            }
        }

        return $maxCorrelative + 1;
    }
}
