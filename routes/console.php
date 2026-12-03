<?php

use App\Jobs\ProcessDespatchJob;
use App\Jobs\ProcessDocumentJob;
use App\Jobs\SendDespatchToSunatJob;
use App\Jobs\SendDocumentToSunatJob;
use App\Models\Despatch;
use App\Models\Document;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('documents:retry-waiting')->everyMinute();
Schedule::command('documents:check-void-tickets')->everyMinute();
Schedule::command('webhooks:retry-failed')->everyMinute();

Artisan::command('haniafacs:process-document {id}', function (string $id) {
    $doc = Document::find($id);
    if ($doc) {
        ProcessDocumentJob::dispatchSync($doc);
    }
})->purpose('Procesa firma XML, envío a SUNAT, correo y webhook de un comprobante en segundo plano');

Artisan::command('haniafacs:send-document {id}', function (string $id) {
    $doc = Document::find($id);
    if ($doc) {
        SendDocumentToSunatJob::dispatchSync($doc);
    }
})->purpose('Envía a SUNAT el XML ya firmado de un comprobante');

Artisan::command('haniafacs:process-despatch {id}', function (string $id) {
    $desp = Despatch::find($id);
    if ($desp) {
        ProcessDespatchJob::dispatchSync($desp);
    }
})->purpose('Procesa firma XML, envío a SUNAT y webhook de una guía de remisión en segundo plano');

Artisan::command('haniafacs:send-despatch {id}', function (string $id) {
    $desp = Despatch::find($id);
    if ($desp) {
        SendDespatchToSunatJob::dispatchSync($desp);
    }
})->purpose('Envía a SUNAT el XML ya firmado de una guía de remisión');
