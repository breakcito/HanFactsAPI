<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDespatchRequest;
use App\Jobs\SendWebhookJob;
use App\Models\Company;
use App\Models\Despatch;
use App\Services\BackgroundDispatcher;
use App\Services\Greenter\PdfGeneratorService;
use App\Services\InternLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DespatchController extends Controller
{
    private function findDespatch(string $identifier): Despatch
    {
        $query = Despatch::query()->where('id', $identifier);
        if (strlen($identifier) === 32 && ctype_xdigit($identifier)) {
            if (DB::getDriverName() === 'sqlite') {
                $found = Despatch::query()->get()->first(fn ($d) => md5($d->id) === $identifier);
                if ($found) {
                    return $found;
                }
            } else {
                $query->orWhereRaw('MD5(id) = ?', [$identifier]);
            }
        }

        return $query->firstOrFail();
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Despatch::query()->with('company');

        if (! $user->isSuperAdmin()) {
            $userCompanyIds = $user->companies()->pluck('id');
            $query->whereIn('company_id', $userCompanyIds);
        }

        if ($request->filled('search')) {
            $search = (string) $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('series', 'like', "%{$search}%")
                    ->orWhere('correlative', 'like', "%{$search}%")
                    ->orWhere('recipient_name', 'like', "%{$search}%")
                    ->orWhere('recipient_doc_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('company_id')) {
            $query->where('company_id', $request->query('company_id'));
        }

        if ($request->filled('series')) {
            $query->where('series', strtoupper((string) $request->query('series')));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->has('is_production')) {
            $query->where('is_production', $request->boolean('is_production'));
        }

        if ($request->has('is_test')) {
            $query->where('is_production', ! $request->boolean('is_test'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('issue_date', '>=', $request->query('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('issue_date', '<=', $request->query('date_to'));
        }

        $despatches = $query->orderByDesc('created_at')->paginate($request->integer('per_page', 15));

        return response()->json([
            'status' => 'success',
            'data' => $despatches,
        ]);
    }

    public function store(StoreDespatchRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $series = strtoupper($validated['series']);
        $company = Company::findOrFail($validated['company_id']);
        $wantsTest = (bool) ($validated['is_test'] ?? $validated['test_mode'] ?? (isset($validated['is_production']) ? ! $validated['is_production'] : false));
        $isProduction = (bool) ($company->is_production && ! $wantsTest);

        $recipient = $validated['recipient'];
        $origin = $validated['origin'];
        $destination = $validated['destination'];
        $carrier = $validated['carrier'] ?? [];
        $driver = $validated['driver'] ?? [];
        $vehicle = $validated['vehicle'] ?? [];

        $typeCode = (string) ($validated['type_code'] ?? '09');
        $establishmentCode = $validated['establishment_code'] ?? ($company->establishment_code ?: '0000');

        // Guardar información desnormalizada de la empresa emisora
        $companyData = [
            'id' => $company->id,
            'ruc' => $company->ruc,
            'business_name' => $company->business_name,
            'trademark_name' => $company->trademark_name,
            'address' => $company->address,
            'ubigeo' => $company->ubigeo,
            'department' => $company->department,
            'province' => $company->province,
            'district' => $company->district,
            'email' => $company->email,
            'phone' => $company->phone,
            'logo_url' => $validated['company_logo'] ?? $company->logo_path,
        ];

        $greExtra = array_filter([
            'shipper' => $validated['shipper'] ?? null,
            'supplier' => $validated['supplier'] ?? null,
            'freight_payer' => $validated['freight_payer'] ?? null,
            'subcontractor' => $validated['subcontractor'] ?? null,
            'indicators' => $validated['indicators'] ?? null,
            'mtc' => $validated['mtc'] ?? ($carrier['mtc'] ?? null),
            'origin_ruc' => $origin['ruc'] ?? null,
            'origin_cod_local' => $origin['cod_local'] ?? null,
            'destination_ruc' => $destination['ruc'] ?? null,
            'destination_cod_local' => $destination['cod_local'] ?? null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        if (! empty($greExtra)) {
            $companyData['gre_extra'] = $greExtra;
        }

        $isReferentialWeight = (bool) ($validated['is_referential_weight'] ?? false);
        $observations = $validated['observations'] ?? null;
        if ($isReferentialWeight && (! $observations || ! str_contains(strtoupper($observations), 'REFERENCIAL'))) {
            $observations = $observations ? ($observations.' - EL PESO ES REFERENCIAL') : 'EL PESO ES REFERENCIAL';
        }

        $vehicleCert = $validated['vehicle_certificate'] ?? ($vehicle['certificate'] ?? null);

        $despatch = DB::transaction(function () use (
            $validated,
            $series,
            $typeCode,
            $establishmentCode,
            $recipient,
            $origin,
            $destination,
            $carrier,
            $driver,
            $vehicle,
            $isProduction,
            $companyData,
            $isReferentialWeight,
            $observations,
            $vehicleCert
        ) {
            $desp = Despatch::create([
                'company_id' => $validated['company_id'],
                'company_data' => $companyData,
                'external_id' => $validated['external_id'] ?? null,
                'is_production' => $isProduction,
                'type_code' => $typeCode,
                'establishment_code' => $establishmentCode,
                'series' => $series,
                'correlative' => $validated['correlative'],
                'issue_date' => $validated['issue_date'],
                'issue_time' => $validated['issue_time'],
                'transfer_date' => $validated['transfer_date'],
                'delivery_date' => $validated['delivery_date'] ?? null,
                'transport_mode' => $validated['transport_mode'] ?? ($typeCode === '31' ? null : '01'),
                'transfer_reason' => $validated['transfer_reason'] ?? ($typeCode === '31' ? null : '01'),
                'transfer_description' => $validated['transfer_description'] ?? null,
                'total_weight' => $validated['total_weight'],
                'weight_unit' => $validated['weight_unit'],
                'packages_count' => $validated['packages_count'],
                'recipient_doc_type' => $recipient['doc_type'],
                'recipient_doc_number' => $recipient['doc_number'],
                'recipient_name' => $recipient['name'],
                'recipient_address' => $recipient['address'] ?? null,
                'recipient_email' => $recipient['email'] ?? null,
                'origin_ubigeo' => $origin['ubigeo'],
                'origin_address' => $origin['address'],
                'destination_ubigeo' => $destination['ubigeo'],
                'destination_address' => $destination['address'],
                'carrier_doc_type' => $carrier['doc_type'] ?? null,
                'carrier_doc_number' => $carrier['doc_number'] ?? null,
                'carrier_name' => $carrier['name'] ?? null,
                'carrier_mtc' => $carrier['mtc'] ?? ($validated['mtc'] ?? null),
                'driver_doc_type' => $driver['doc_type'] ?? null,
                'driver_doc_number' => $driver['doc_number'] ?? null,
                'driver_name' => $driver['name'] ?? null,
                'driver_license' => $driver['license'] ?? null,
                'vehicle_plate' => $vehicle['plate'] ?? null,
                'secondary_vehicle_plate' => $vehicle['secondary_plate'] ?? null,
                'vehicle_certificate' => $vehicleCert,
                'observations' => $observations,
                'is_referential_weight' => $isReferentialWeight,
                'related_documents' => $validated['related_documents'] ?? null,
                'status' => 'pending',
            ]);

            foreach ($validated['items'] as $item) {
                $desp->items()->create([
                    'internal_code' => $item['internal_code'] ?? null,
                    'description' => $item['description'],
                    'unit_code' => $item['unit_code'] ?? 'NIU',
                    'quantity' => $item['quantity'],
                ]);
            }

            return $desp;
        });

        // Dispatch background processing without blocking HTTP response
        BackgroundDispatcher::dispatchDespatch($despatch);

        InternLogService::log([
            'level' => 'info',
            'channel' => 'despatch',
            'event' => 'despatch.queued',
            'message' => "Guía {$despatch->getDocumentNumber()} recibida y encolada para procesamiento.",
            'user_id' => $request->user()?->getKey(),
            'company_id' => $despatch->company_id,
            'document_number' => $despatch->getDocumentNumber(),
            'status_code' => 202,
            'context' => [
                'despatch_id' => $despatch->id,
                'type_code' => $despatch->type_code,
                'transport_mode' => $despatch->transport_mode,
                'is_production' => (bool) $despatch->is_production,
            ],
        ]);

        $baseUrl = rtrim(config('app.url', 'http://localhost'), '/');

        return response()->json([
            'status' => 'success',
            'message' => 'Guía de remisión recibida y encolada para procesamiento.',
            'data' => [
                'id' => $despatch->id,
                'md5' => md5($despatch->id),
                'external_id' => $despatch->external_id,
                'document' => $despatch->getDocumentNumber(),
                'type_code' => $despatch->type_code,
                'status' => 'pending',
                'is_production' => (bool) $despatch->is_production,
                'is_test' => ! $despatch->is_production,
                'links' => [
                    'pdf' => "{$baseUrl}/api/v1/despatches/{$despatch->id}/pdf",
                    'pdf_md5' => "{$baseUrl}/api/v1/despatches/".md5($despatch->id).'/pdf',
                    'xml' => "{$baseUrl}/api/v1/despatches/{$despatch->id}/xml",
                    'cdr' => "{$baseUrl}/api/v1/despatches/{$despatch->id}/cdr",
                ],
            ],
        ], 202);
    }

    public function show(Request $request, string $identifier): JsonResponse
    {
        $despatch = $this->findDespatch($identifier);
        $user = $request->user();
        abort_if(! $user->isSuperAdmin() && $despatch->company->user_id !== $user->id, 403, 'No tiene autorización para consultar esta guía de remisión.');

        $despatch->loadMissing(['company', 'items']);
        $baseUrl = rtrim(config('app.url', 'http://localhost'), '/');

        return response()->json([
            'status' => 'success',
            'data' => [
                'id' => $despatch->id,
                'md5' => md5($despatch->id),
                'company_id' => $despatch->company_id,
                'company_data' => $despatch->company_data,
                'external_id' => $despatch->external_id,
                'document_type' => $despatch->type_code,
                'series' => $despatch->series,
                'correlative' => $despatch->correlative,
                'document_number' => $despatch->getDocumentNumber(),
                'status' => $despatch->status,
                'is_production' => (bool) $despatch->is_production,
                'is_test' => ! $despatch->is_production,
                'issue_date' => $despatch->issue_date->toDateString(),
                'issue_time' => $despatch->issue_time,
                'transfer_date' => $despatch->transfer_date->toDateString(),
                'delivery_date' => $despatch->delivery_date?->toDateString(),
                'transport_mode' => $despatch->transport_mode,
                'transfer_reason' => $despatch->transfer_reason,
                'transfer_description' => $despatch->transfer_description,
                'total_weight' => (float) $despatch->total_weight,
                'weight_unit' => $despatch->weight_unit,
                'packages_count' => $despatch->packages_count,
                'is_referential_weight' => (bool) $despatch->is_referential_weight,
                'observations' => $despatch->observations,
                'recipient' => [
                    'doc_type' => $despatch->recipient_doc_type,
                    'doc_number' => $despatch->recipient_doc_number,
                    'name' => $despatch->recipient_name,
                    'address' => $despatch->recipient_address,
                    'email' => $despatch->recipient_email,
                ],
                'origin' => [
                    'ubigeo' => $despatch->origin_ubigeo,
                    'address' => $despatch->origin_address,
                ],
                'destination' => [
                    'ubigeo' => $despatch->destination_ubigeo,
                    'address' => $despatch->destination_address,
                ],
                'carrier' => [
                    'doc_type' => $despatch->carrier_doc_type,
                    'doc_number' => $despatch->carrier_doc_number,
                    'name' => $despatch->carrier_name,
                    'mtc' => $despatch->carrier_mtc,
                ],
                'driver' => [
                    'doc_type' => $despatch->driver_doc_type,
                    'doc_number' => $despatch->driver_doc_number,
                    'name' => $despatch->driver_name,
                    'license' => $despatch->driver_license,
                ],
                'vehicle' => [
                    'plate' => $despatch->vehicle_plate,
                    'secondary_plate' => $despatch->secondary_vehicle_plate,
                    'certificate' => $despatch->vehicle_certificate,
                ],
                'related_documents' => $despatch->related_documents,
                'sunat' => [
                    'ticket' => $despatch->ticket ?? $despatch->sunat_ticket,
                    'code' => $despatch->sunat_code,
                    'description' => $despatch->sunat_description,
                    'notes' => $despatch->sunat_notes,
                ],
                'hash' => $despatch->hash,
                'links' => [
                    'xml' => "{$baseUrl}/api/v1/despatches/{$despatch->id}/xml",
                    'cdr' => "{$baseUrl}/api/v1/despatches/{$despatch->id}/cdr",
                    'pdf' => "{$baseUrl}/api/v1/despatches/{$despatch->id}/pdf",
                    'pdf_md5' => "{$baseUrl}/api/v1/despatches/".md5($despatch->id).'/pdf',
                ],
                'items' => $despatch->items,
            ],
        ]);
    }

    public function void(Request $request, string $identifier): JsonResponse
    {
        $despatch = $this->findDespatch($identifier);
        $user = $request->user();
        abort_if(! $user->isSuperAdmin() && $despatch->company->user_id !== $user->id, 403, 'No tiene autorización para anular esta guía de remisión.');

        $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:250'],
        ]);

        if ($despatch->status === 'voided') {
            return response()->json([
                'status' => 'error',
                'message' => 'La guía ya se encuentra anulada.',
            ], 422);
        }

        if ($despatch->status !== 'accepted') {
            return response()->json([
                'status' => 'error',
                'message' => 'Solo se pueden anular guías previamente aceptadas por SUNAT.',
            ], 422);
        }

        $reason = (string) $request->input('reason');
        $despatch->update([
            'status' => 'voided',
            'void_reason' => $reason,
            'void_sunat_description' => 'Guía dejada sin efecto administrativo antes del inicio del traslado conforme a normativa SUNAT.',
            'voided_at' => now(),
        ]);

        SendWebhookJob::dispatch($despatch, 'despatch.voided')->onQueue('webhooks');

        InternLogService::log([
            'level' => 'info',
            'channel' => 'despatch',
            'event' => 'despatch.voided',
            'message' => "Guía {$despatch->getDocumentNumber()} anulada administrativamente.",
            'user_id' => $user->getKey(),
            'company_id' => $despatch->company_id,
            'document_number' => $despatch->getDocumentNumber(),
            'status_code' => 200,
            'context' => [
                'despatch_id' => $despatch->id,
                'reason' => $reason,
            ],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Guía de remisión anulada exitosamente.',
            'data' => [
                'id' => $despatch->id,
                'external_id' => $despatch->external_id,
                'document' => $despatch->getDocumentNumber(),
                'status' => 'voided',
                'reason' => $reason,
            ],
        ]);
    }

    public function xml(string $identifier): Response|JsonResponse
    {
        $despatch = $this->findDespatch($identifier);

        if ($despatch->xml_content) {
            $filename = "{$despatch->getSunatFileName()}.xml";

            return response($despatch->xml_content, 200, [
                'Content-Type' => 'application/xml',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ]);
        }

        $disk = config('factos.storage_disk', 'local');
        if ($despatch->xml_path && Storage::disk($disk)->exists($despatch->xml_path)) {
            /** @var string $xml */
            $xml = Storage::disk($disk)->get($despatch->xml_path);
            $filename = "{$despatch->getSunatFileName()}.xml";

            return response($xml, 200, [
                'Content-Type' => 'application/xml',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ]);
        }

        return response()->json([
            'status' => 'error',
            'message' => 'Archivo XML no encontrado o guía aún no firmada.',
        ], 404);
    }

    public function cdr(string $identifier): Response|JsonResponse
    {
        $despatch = $this->findDespatch($identifier);

        if ($despatch->cdr_content) {
            $cdrZip = base64_decode($despatch->cdr_content);
            $filename = "R-{$despatch->getSunatFileName()}.zip";

            return response($cdrZip, 200, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ]);
        }

        $disk = config('factos.storage_disk', 'local');
        if ($despatch->cdr_path && Storage::disk($disk)->exists($despatch->cdr_path)) {
            /** @var string $cdrZip */
            $cdrZip = Storage::disk($disk)->get($despatch->cdr_path);
            $filename = "R-{$despatch->getSunatFileName()}.zip";

            return response($cdrZip, 200, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            ]);
        }

        return response()->json([
            'status' => 'error',
            'message' => 'Archivo CDR no disponible para esta guía.',
        ], 404);
    }

    public function pdf(string $identifier, PdfGeneratorService $pdfService): Response|JsonResponse
    {
        $despatch = $this->findDespatch($identifier);

        $pdfBytes = $pdfService->renderPdfBytes($despatch);
        $filename = "{$despatch->getSunatFileName()}.pdf";

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$filename}\"",
        ]);
    }

    public function resend(Request $request, string $identifier): JsonResponse
    {
        $despatch = $this->findDespatch($identifier);
        $user = $request->user();
        abort_if(! $user->isSuperAdmin() && $despatch->company->user_id !== $user->id, 403, 'No tiene autorización para reenviar esta guía.');

        if (in_array($despatch->status, ['accepted', 'voided'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'La guía ya fue aceptada o anulada ante SUNAT.',
            ], 422);
        }

        $onlySend = ! empty($despatch->xml_content) && in_array($despatch->status, ['signed', 'waiting_sunat'], true);
        BackgroundDispatcher::dispatchDespatch($despatch, $onlySend);

        InternLogService::log([
            'level' => 'info',
            'channel' => 'despatch',
            'event' => 'despatch.resend',
            'message' => "Reenvío encolado para guía {$despatch->getDocumentNumber()}.",
            'user_id' => $user->getKey(),
            'company_id' => $despatch->company_id,
            'document_number' => $despatch->getDocumentNumber(),
            'status_code' => 202,
            'context' => [
                'despatch_id' => $despatch->id,
                'only_send' => $onlySend,
                'status' => $despatch->status,
            ],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Reenvío de la guía encolado hacia SUNAT.',
            'data' => [
                'id' => $despatch->id,
                'document' => $despatch->getDocumentNumber(),
                'status' => $despatch->status,
            ],
        ], 202);
    }
}
