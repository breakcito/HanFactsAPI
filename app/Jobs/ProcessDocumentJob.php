<?php

namespace App\Jobs;

use App\Models\Document;
use App\Services\Greenter\GreenterInvoiceBuilder;
use App\Services\Greenter\GreenterService;
use App\Services\Greenter\PdfGeneratorService;
use App\Services\InternLogService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessDocumentJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public Document $document
    ) {
        $this->onQueue('high');
    }

    public function handle(
        GreenterInvoiceBuilder $builder,
        GreenterService $greenterService,
        PdfGeneratorService $pdfService
    ): void {
        $start = hrtime(true);
        $this->document->loadMissing(['company', 'items']);

        // 1. Generate UBL 2.1 XML and digitally sign with company certificate
        $signResult = $greenterService->signDocument($this->document);

        $this->document->hash = $signResult['hash'];
        $this->document->xml_content = $signResult['xml'];
        $this->document->xml_path = null;
        $this->document->pdf_path = null;
        $this->document->status = 'signed';
        $this->document->save();

        InternLogService::log([
            'level' => 'info',
            'channel' => 'xml',
            'event' => 'document.signed',
            'message' => "Comprobante {$this->document->getDocumentNumber()} firmado y encolado hacia SUNAT.",
            'company_id' => $this->document->company_id,
            'document_number' => $this->document->getDocumentNumber(),
            'duration_ms' => (hrtime(true) - $start) / 1_000_000,
            'context' => [
                'document_id' => $this->document->id,
                'hash' => $this->document->hash,
            ],
        ]);

        // Dispatch job to send the signed XML to SUNAT
        SendDocumentToSunatJob::dispatch($this->document)->onQueue('sunat');
    }

    public function failed(?Throwable $exception): void
    {
        $this->document->update([
            'status' => 'failed',
            'sunat_description' => $exception?->getMessage() ?? 'Error al procesar el comprobante.',
        ]);

        InternLogService::log([
            'level' => 'error',
            'channel' => 'xml',
            'event' => 'document.process_failed',
            'message' => $exception?->getMessage() ?? 'Error al procesar el comprobante.',
            'company_id' => $this->document->company_id,
            'document_number' => $this->document->getDocumentNumber(),
            'context' => [
                'document_id' => $this->document->id,
                'exception' => $exception,
            ],
        ]);
    }
}
