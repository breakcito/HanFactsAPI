<?php

namespace App\Jobs;

use App\Models\Despatch;
use App\Services\Greenter\GreenterService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SendDespatchToSunatJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        public Despatch $despatch
    ) {
        $this->onQueue('sunat');
    }

    public function handle(GreenterService $greenterService): void
    {
        $this->despatch->loadMissing('company');
        $company = $this->despatch->company;

        if (in_array($this->despatch->status, ['accepted', 'voided'])) {
            return;
        }

        $signedXml = $this->despatch->xml_content;
        if (!$signedXml) {
            $disk = config('filesystems.default', 'local');
            if ($this->despatch->xml_path && Storage::disk($disk)->exists($this->despatch->xml_path)) {
                $signedXml = Storage::disk($disk)->get($this->despatch->xml_path);
            } else {
                Log::error("Guía XML no encontrado para {$this->despatch->id}");
                $this->despatch->update([
                    'status' => 'failed',
                    'sunat_description' => 'Archivo XML firmado no encontrado.',
                ]);

                return;
            }
        }

        try {
            // If already has ticket, verify ticket status
            if ($this->despatch->ticket) {
                $statusResult = ($this->despatch->is_production === $company->is_production)
                    ? $greenterService->checkDespatchTicketStatus($company, $this->despatch->ticket)
                    : $greenterService->checkDespatchTicketStatus($company, $this->despatch->ticket, $this->despatch->is_production);

                if ($statusResult->isSuccess()) {
                    $cdrZip = $statusResult->getCdrZip();
                    $cdrPath = $cdrZip ? $greenterService->saveCdr($this->despatch, $cdrZip) : null;
                    $cdrResponse = $statusResult->getCdrResponse();

                    $this->despatch->update([
                        'status' => 'accepted',
                        'sunat_code' => $cdrResponse ? (string) $cdrResponse->getCode() : '0',
                        'sunat_description' => $cdrResponse?->getDescription() ?? 'Guía aceptada por SUNAT.',
                        'sunat_notes' => $cdrResponse?->getNotes(),
                        'cdr_path' => $cdrPath,
                        'cdr_content' => $cdrZip ? base64_encode($cdrZip) : null,
                    ]);

                    SendWebhookJob::dispatch($this->despatch, 'despatch.accepted')->onQueue('webhooks');

                    return;
                }

                $code = (string) $statusResult->getCode();
                if ($code === '98' || $code === '098') {
                    $this->handleRetry('Ticket en proceso en SUNAT.');

                    return;
                }

                $error = $statusResult->getError();
                $this->despatch->update([
                    'status' => 'rejected',
                    'sunat_code' => $code ?: 'UNKNOWN',
                    'sunat_description' => $error?->getMessage() ?? 'Guía rechazada por SUNAT.',
                ]);

                SendWebhookJob::dispatch($this->despatch, 'despatch.rejected')->onQueue('webhooks');

                return;
            }

            // Send via modern GRE REST API
            $result = $greenterService->sendSignedDespatchXml($this->despatch, $signedXml);

            if ($result->isSuccess()) {
                $ticket = $result->getTicket();

                if ($ticket) {
                    $this->despatch->ticket = $ticket;
                    $this->despatch->save();

                    // Immediately query ticket status
                    $statusResult = ($this->despatch->is_production === $company->is_production)
                        ? $greenterService->checkDespatchTicketStatus($company, $ticket)
                        : $greenterService->checkDespatchTicketStatus($company, $ticket, $this->despatch->is_production);

                    if ($statusResult->isSuccess()) {
                        $cdrZip = $statusResult->getCdrZip();
                        $cdrPath = $cdrZip ? $greenterService->saveCdr($this->despatch, $cdrZip) : null;
                        $cdrResponse = $statusResult->getCdrResponse();

                        $this->despatch->update([
                            'status' => 'accepted',
                            'sunat_code' => $cdrResponse ? (string) $cdrResponse->getCode() : '0',
                            'sunat_description' => $cdrResponse?->getDescription() ?? 'Guía aceptada por SUNAT.',
                            'sunat_notes' => $cdrResponse?->getNotes(),
                            'cdr_path' => $cdrPath,
                            'cdr_content' => $cdrZip ? base64_encode($cdrZip) : null,
                        ]);

                        SendWebhookJob::dispatch($this->despatch, 'despatch.accepted')->onQueue('webhooks');

                        return;
                    }

                    $code = (string) $statusResult->getCode();
                    if ($code === '98' || $code === '098') {
                        // Ticket is still processing in SUNAT
                        $this->despatch->update([
                            'status' => 'waiting_sunat',
                            'sunat_code' => $code,
                            'sunat_description' => 'Guía enviada a SUNAT. Ticket en procesamiento: ' . $ticket,
                            'next_retry_at' => Carbon::now()->addMinutes(1),
                        ]);

                        SendWebhookJob::dispatch($this->despatch, 'despatch.waiting')->onQueue('webhooks');

                        return;
                    }

                    $statusError = $statusResult->getError();
                    $this->despatch->update([
                        'status' => 'rejected',
                        'sunat_code' => $statusError?->getCode() ?: ($code ?: 'UNKNOWN'),
                        'sunat_description' => $statusError?->getMessage() ?? 'Guía rechazada por SUNAT.',
                    ]);

                    SendWebhookJob::dispatch($this->despatch, 'despatch.rejected')->onQueue('webhooks');

                    return;
                }
            }

            // Error devuelto por SUNAT GRE REST API: distinguir rechazo definitivo (2000-3999) vs fallo temporal
            $error = $result->getError();
            $code = trim((string) ($error?->getCode() ?? ''));
            $message = $error?->getMessage() ?? 'Error desconocido de SUNAT.';

            if ($this->isDefinitiveRejection($code)) {
                $this->despatch->update([
                    'status' => 'rejected',
                    'sunat_code' => $code ?: 'UNKNOWN',
                    'sunat_description' => $message,
                ]);

                SendWebhookJob::dispatch($this->despatch, 'despatch.rejected')->onQueue('webhooks');
            } else {
                $this->handleRetry($message, $code ?: null);
            }

        } catch (Throwable $e) {
            $this->handleRetry('Error de conexión con SUNAT: ' . $e->getMessage());
        }
    }

    private function isDefinitiveRejection(string $code): bool
    {
        if (!ctype_digit($code)) {
            return false;
        }

        $num = (int) $code;

        return ($num >= 2000 && $num <= 3999) || $num === 1033;
    }

    private function handleRetry(string $errorMessage, ?string $errorCode = null): void
    {
        $retries = $this->despatch->retry_count + 1;
        $delays = config('haniafacs.retry_delays', [60, 300, 900, 3600, 14400]);
        $attemptIndex = min($retries - 1, count($delays) - 1);
        $secondsDelay = $delays[$attemptIndex];

        $update = [
            'status' => 'waiting_sunat',
            'retry_count' => $retries,
            'next_retry_at' => Carbon::now()->addSeconds($secondsDelay),
            'sunat_description' => $errorMessage,
        ];
        if ($errorCode !== null) {
            $update['sunat_code'] = $errorCode;
        }

        $this->despatch->update($update);

        SendWebhookJob::dispatch($this->despatch, 'despatch.waiting')->onQueue('webhooks');
    }
}
