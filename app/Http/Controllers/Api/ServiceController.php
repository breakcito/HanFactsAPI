<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\ApisPeruService;
use App\Services\GetFacsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

class ServiceController extends Controller
{
    public function __construct(
        protected ApisPeruService $apisPeruService,
        protected GetFacsService $getFacsService
    ) {}

    public function dni(string $number): JsonResponse
    {
        if (! preg_match('/^\d{8}$/', $number)) {
            return response()->json([
                'status' => 'error',
                'message' => 'El número de DNI debe contener exactamente 8 dígitos.',
            ], 422);
        }

        try {
            $data = $this->apisPeruService->getDni($number);

            return response()->json([
                'status' => 'success',
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 404);
        }
    }

    public function ruc(string $number): JsonResponse
    {
        if (! preg_match('/^(10|15|17|20)\d{9}$/', $number)) {
            return response()->json([
                'status' => 'error',
                'message' => 'El número de RUC debe tener 11 dígitos y comenzar con 10, 15, 17 o 20.',
            ], 422);
        }

        try {
            $data = $this->apisPeruService->getRuc($number);

            return response()->json([
                'status' => 'success',
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 404);
        }
    }

    public function exchangeRate(Request $request): JsonResponse
    {
        $source = strtolower((string) ($request->query('source', 'sunat') ?: 'sunat'));
        if (! in_array($source, ['sunat', 'sbs'], true)) {
            $source = 'sunat';
        }
        $rawDate = $request->query('date');
        $date = is_string($rawDate) && $rawDate !== '' ? $rawDate : null;

        try {
            $data = $this->apisPeruService->getExchangeRate($source, $date);

            return response()->json([
                'status' => 'success',
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 404);
        }
    }

    public function receivedInvoice(Request $request): JsonResponse
    {
        @set_time_limit(120);

        $validated = $request->validate([
            'company_id' => ['required', 'uuid', 'exists:companies,id'],
            'supplier_ruc' => ['required', 'string', 'size:11', 'regex:/^(10|15|17|20)\d{9}$/'],
            'type_code' => ['nullable', 'string', 'in:01,03,07,08'],
            'series' => ['required', 'string', 'max:4'],
            'correlative' => ['required', 'string', 'max:12'],
            'issue_date' => ['nullable', 'date_format:Y-m-d'],
            'strategy' => ['nullable', 'string', 'in:auto,gre_wizard,cpe_recibidos'],
        ]);

        /** @var Company $company */
        $company = Company::query()->findOrFail($validated['company_id']);
        $user = $request->user();

        if (! $user?->isSuperAdmin() && $company->user_id !== $user?->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'No tiene autorización para consultar comprobantes recibidos de esta empresa.',
            ], 403);
        }

        try {
            $strategy = (string) ($validated['strategy'] ?? 'auto');
            $result = $this->getFacsService->lookupReceivedInvoice($company, $validated, $strategy);
            $statusCode = (int) ($result['http_status'] ?? 200);
            unset($result['http_status']);

            return response()->json($result, $statusCode);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'error_code' => 'missing_sol_credentials',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function parseInvoiceXml(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'content' => ['required', 'string'],
            'is_base64' => ['nullable', 'boolean'],
        ]);

        try {
            $isBase64 = array_key_exists('is_base64', $validated)
                ? (bool) $validated['is_base64']
                : true;

            $data = $this->getFacsService->parseInvoiceXml($validated['content'], $isBase64);

            return response()->json([
                'status' => 'success',
                'data' => $data,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage() ?: 'No se pudo procesar el contenido XML/ZIP.',
            ], 422);
        }
    }
}
