<?php

namespace App\Jobs;

use App\Models\Despatch;
use App\Services\Greenter\GreenterService;
use App\Services\Greenter\PdfGeneratorService;
use App\Services\InternLogService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessDespatchJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public Despatch $despatch
    ) {
        $this->onQueue('high');
    }

    public function handle(
        GreenterService $greenterService,
        PdfGeneratorService $pdfService
    ): void {
        $start = hrtime(true);
        $this->despatch->loadMissing(['company', 'items']);

        // 1. Generate UBL 2.1 XML and digitally sign with company certificate
        $signResult = $greenterService->signDespatch($this->despatch);

        $this->despatch->hash = $signResult['hash'];
        $this->despatch->xml_content = $signResult['xml'];
        $this->despatch->xml_path = null;
        $this->despatch->pdf_path = null;
        $this->despatch->status = 'signed';
        $this->despatch->save();

        InternLogService::log([
            'level' => 'info',
            'channel' => 'xml',
            'event' => 'despatch.signed',
            'message' => "Guía {$this->despatch->getDocumentNumber()} firmada y encolada hacia SUNAT.",
            'company_id' => $this->despatch->company_id,
            'document_number' => $this->despatch->getDocumentNumber(),
            'duration_ms' => (hrtime(true) - $start) / 1_000_000,
            'context' => [
                'despatch_id' => $this->despatch->id,
                'type_code' => $this->despatch->type_code,
                'hash' => $this->despatch->hash,
            ],
        ]);

        // Dispatch job to send the signed XML to SUNAT
        SendDespatchToSunatJob::dispatch($this->despatch)->onQueue('sunat');
    }

    public function failed(?Throwable $exception): void
    {
        $this->despatch->update([
            'status' => 'failed',
            'sunat_description' => $exception?->getMessage() ?? 'Error al procesar la guía de remisión.',
        ]);

        InternLogService::log([
            'level' => 'error',
            'channel' => 'xml',
            'event' => 'despatch.process_failed',
            'message' => $exception?->getMessage() ?? 'Error al procesar la guía de remisión.',
            'company_id' => $this->despatch->company_id,
            'document_number' => $this->despatch->getDocumentNumber(),
            'context' => [
                'despatch_id' => $this->despatch->id,
                'exception' => $exception,
            ],
        ]);
    }
}
