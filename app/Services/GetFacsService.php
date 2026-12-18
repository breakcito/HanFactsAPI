<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use SimpleXMLElement;
use Throwable;
use ZipArchive;

class GetFacsService
{
    /**
     * Lookup and download a received invoice/document from SUNAT via getfacs.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    public function lookupReceivedInvoice(Company $company, array $document, string $strategy = 'auto'): array
    {
        $ruc = trim((string) $company->ruc);
        $solUser = trim((string) $company->sol_user);
        $solPass = trim((string) $company->sol_pass);

        if ($ruc === '' || $solUser === '' || $solPass === '') {
            throw new InvalidArgumentException('La empresa debe tener configurados RUC, usuario SOL y clave SOL para consultar comprobantes recibidos.');
        }

        $supplierRuc = trim((string) ($document['supplier_ruc'] ?? ''));
        $typeCode = trim((string) ($document['type_code'] ?? '01')) ?: '01';
        $series = strtoupper(trim((string) ($document['series'] ?? '')));
        $correlative = ltrim(trim((string) ($document['correlative'] ?? '')), '0') ?: '0';
        $issueDate = isset($document['issue_date']) && $document['issue_date'] !== ''
            ? (string) $document['issue_date']
            : null;

        $documentNumber = "{$supplierRuc}-{$typeCode}-{$series}-{$correlative}";
        $endpoint = $this->baseUrl().'/api/v1/documents/lookup';
        $startedAt = microtime(true);

        InternLogService::log([
            'level' => 'info',
            'channel' => 'getfacs',
            'event' => 'lookup_received_invoice_attempt',
            'message' => "Consultando comprobante recibido {$documentNumber} mediante getfacs.",
            'company_id' => $company->id,
            'document_number' => $documentNumber,
            'context' => [
                'company_ruc' => $ruc,
                'sol_user' => $solUser,
                'supplier_ruc' => $supplierRuc,
                'type_code' => $typeCode,
                'series' => $series,
                'correlative' => $correlative,
                'issue_date' => $issueDate,
                'strategy' => $strategy,
            ],
        ]);

        $payload = [
            'credentials' => [
                'ruc' => $ruc,
                'sol_user' => $solUser,
                'sol_pass' => $solPass,
            ],
            'document' => [
                'supplier_ruc' => $supplierRuc,
                'type_code' => $typeCode,
                'series' => $series,
                'correlative' => $correlative,
                'issue_date' => $issueDate,
            ],
            'strategy' => $strategy,
        ];

        try {
            $response = $this->client()->post($endpoint, $payload);
            $durationMs = (microtime(true) - $startedAt) * 1000;
            $rawJson = $response->json();
            $json = is_array($rawJson) ? $rawJson : [];

            if ($response->successful() && ($json['status'] ?? null) !== 'error' && ($json['success'] ?? true) !== false) {
                $data = isset($json['data']) && is_array($json['data']) ? $json['data'] : $json;

                InternLogService::log([
                    'level' => 'info',
                    'channel' => 'getfacs',
                    'event' => 'lookup_received_invoice_success',
                    'message' => "Comprobante recibido {$documentNumber} consultado correctamente.",
                    'company_id' => $company->id,
                    'document_number' => $documentNumber,
                    'status_code' => 200,
                    'duration_ms' => $durationMs,
                    'context' => [
                        'strategy' => $strategy,
                    ],
                ]);

                return [
                    'http_status' => 200,
                    'status' => 'success',
                    'data' => $data,
                ];
            }

            $error = $this->normalizeLookupError($response->status(), $json, $response->body());

            InternLogService::log([
                'level' => $error['http_status'] >= 500 ? 'error' : 'warning',
                'channel' => 'getfacs',
                'event' => 'lookup_received_invoice_failed',
                'message' => $error['message'],
                'company_id' => $company->id,
                'document_number' => $documentNumber,
                'status_code' => $error['http_status'],
                'duration_ms' => $durationMs,
                'context' => [
                    'error_code' => $error['error_code'],
                    'upstream_status' => $response->status(),
                    'strategy' => $strategy,
                ],
            ]);

            return $error;
        } catch (ConnectionException $e) {
            $durationMs = (microtime(true) - $startedAt) * 1000;

            InternLogService::log([
                'level' => 'error',
                'channel' => 'getfacs',
                'event' => 'lookup_received_invoice_unreachable',
                'message' => 'No se pudo conectar con el microservicio getfacs.',
                'company_id' => $company->id,
                'document_number' => $documentNumber,
                'status_code' => 502,
                'duration_ms' => $durationMs,
                'context' => [
                    'error_code' => 'sunat_unavailable',
                    'exception' => $e->getMessage(),
                ],
            ]);

            return [
                'http_status' => 502,
                'status' => 'error',
                'error_code' => 'sunat_unavailable',
                'message' => 'El servicio de consulta SUNAT no está disponible en este momento.',
            ];
        } catch (Throwable $e) {
            $durationMs = (microtime(true) - $startedAt) * 1000;

            InternLogService::log([
                'level' => 'error',
                'channel' => 'getfacs',
                'event' => 'lookup_received_invoice_exception',
                'message' => 'Error inesperado consultando comprobante recibido en getfacs.',
                'company_id' => $company->id,
                'document_number' => $documentNumber,
                'status_code' => 502,
                'duration_ms' => $durationMs,
                'context' => [
                    'error_code' => 'sunat_unavailable',
                    'exception' => $e->getMessage(),
                ],
            ]);

            return [
                'http_status' => 502,
                'status' => 'error',
                'error_code' => 'sunat_unavailable',
                'message' => 'No se pudo completar la consulta del comprobante en SUNAT.',
            ];
        }
    }

    /**
     * Parse a UBL 2.1 XML or ZIP invoice/credit note/debit note via getfacs,
     * falling back to a built-in PHP parser when getfacs is unreachable.
     *
     * @return array<string, mixed>
     */
    public function parseInvoiceXml(string $content, bool $isBase64 = true): array
    {
        $endpoint = $this->baseUrl().'/api/v1/documents/parse-xml';

        try {
            $response = $this->client()
                ->connectTimeout(5)
                ->post($endpoint, [
                    'content' => $content,
                    'is_base64' => $isBase64,
                ]);

            $rawJson = $response->json();
            $json = is_array($rawJson) ? $rawJson : [];

            if ($response->successful()) {
                return isset($json['data']) && is_array($json['data']) ? $json['data'] : $json;
            }

            if ($response->clientError()) {
                $message = $this->extractErrorMessage($json) ?: 'El archivo XML o ZIP no es válido.';

                throw new InvalidArgumentException($message);
            }
        } catch (ConnectionException $e) {
            InternLogService::log([
                'level' => 'warning',
                'channel' => 'getfacs',
                'event' => 'parse_xml_local_fallback',
                'message' => 'Microservicio getfacs no disponible; usando parser PHP UBL 2.1 local.',
                'context' => [
                    'exception' => $e->getMessage(),
                ],
            ]);

            return $this->parseXmlLocally($content, $isBase64);
        }

        // If getfacs returned a 5xx error, fall back to local parsing so XML/ZIP import still works
        return $this->parseXmlLocally($content, $isBase64);
    }

    /**
     * Built-in UBL 2.1 XML / ZIP parser fallback.
     *
     * @return array<string, mixed>
     */
    public function parseXmlLocally(string $content, bool $isBase64 = true): array
    {
        $raw = $this->decodeRawContent($content, $isBase64);
        $xmlString = $this->extractXmlFromBinary($raw);

        // Strip UTF-8 BOM if present
        $xmlString = (string) preg_replace('/^\xEF\xBB\xBF/', '', $xmlString);
        $xmlString = trim($xmlString);

        if ($xmlString === '' || ! str_starts_with($xmlString, '<')) {
            throw new InvalidArgumentException('El contenido proporcionado no contiene un XML válido.');
        }

        $previousUseErrors = libxml_use_internal_errors(true);

        try {
            $xml = new SimpleXMLElement($xmlString, LIBXML_NONET | LIBXML_NOCDATA);
        } catch (Throwable) {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUseErrors);

            throw new InvalidArgumentException('No se pudo parsear el archivo XML UBL 2.1.');
        }

        libxml_clear_errors();
        libxml_use_internal_errors($previousUseErrors);

        $rootName = $xml->getName();
        if (! in_array($rootName, ['Invoice', 'CreditNote', 'DebitNote'], true)) {
            throw new InvalidArgumentException("Tipo de documento UBL no soportado: {$rootName}.");
        }

        $namespaces = $xml->getNamespaces(true);
        $cbcNs = $namespaces['cbc'] ?? 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';
        $cacNs = $namespaces['cac'] ?? 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

        $cbc = $xml->children($cbcNs);
        $cac = $xml->children($cacNs);

        $fullId = trim((string) ($cbc->ID ?? ''));
        $series = '';
        $correlative = '';
        if (str_contains($fullId, '-')) {
            [$seriesPart, $correlativePart] = explode('-', $fullId, 2);
            $series = strtoupper(trim($seriesPart));
            $correlative = trim($correlativePart);
        }

        $typeCode = match ($rootName) {
            'CreditNote' => '07',
            'DebitNote' => '08',
            default => trim((string) ($cbc->InvoiceTypeCode ?? '')) ?: (str_starts_with($series, 'B') ? '03' : '01'),
        };

        $documentType = match ($rootName) {
            'CreditNote' => 'credit_note',
            'DebitNote' => 'debit_note',
            default => $typeCode === '03' ? 'boleta' : 'invoice',
        };

        $currency = trim((string) ($cbc->DocumentCurrencyCode ?? '')) ?: 'PEN';
        $issueDate = trim((string) ($cbc->IssueDate ?? '')) ?: null;
        $issueTime = trim((string) ($cbc->IssueTime ?? '')) ?: null;
        $dueDate = trim((string) ($cbc->DueDate ?? '')) ?: null;

        $supplier = $this->extractParty($cac->AccountingSupplierParty ?? null, $cbcNs, $cacNs);
        $customer = $this->extractParty($cac->AccountingCustomerParty ?? null, $cbcNs, $cacNs);
        $paymentTerms = $this->extractPaymentTerms($cac->PaymentTerms ?? null, $cbcNs);

        if ($dueDate === null && $paymentTerms['due_date'] !== null) {
            $dueDate = $paymentTerms['due_date'];
        }

        $totals = $this->extractTotals($cac, $rootName, $cbcNs, $cacNs);
        $items = $this->extractLines($cac, $rootName, $cbcNs, $cacNs);

        $notes = [];
        if (isset($cbc->Note)) {
            foreach ($cbc->Note as $noteNode) {
                $noteText = trim((string) $noteNode);
                if ($noteText !== '') {
                    $notes[] = $noteText;
                }
            }
        }

        $reference = $this->extractReferenceDocument($cac, $cbcNs, $cacNs);

        return [
            'parser' => 'php_local',
            'document_type' => $documentType,
            'type_code' => $typeCode,
            'id' => $fullId,
            'series' => $series,
            'correlative' => $correlative,
            'issue_date' => $issueDate,
            'issue_time' => $issueTime,
            'due_date' => $dueDate,
            'currency' => $currency,
            'supplier' => $supplier,
            'customer' => $customer,
            'supplier_doc_type' => $supplier['doc_type'],
            'supplier_doc_number' => $supplier['doc_number'],
            'supplier_name' => $supplier['name'],
            'taxable_base' => $totals['taxable_base'],
            'igv' => $totals['igv'],
            'exonerated' => $totals['exonerated'],
            'unaffected' => $totals['unaffected'],
            'free' => $totals['free'],
            'other_taxes' => $totals['other_taxes'],
            'total' => $totals['total'],
            'totals' => $totals,
            'payment_terms' => $paymentTerms,
            'reference_document' => $reference,
            'notes' => $notes,
            'items' => $items,
        ];
    }

    protected function baseUrl(): string
    {
        return rtrim((string) config('factos.getfacs.url', 'http://127.0.0.1:8090'), '/');
    }

    protected function client(): PendingRequest
    {
        $timeout = max(5, (int) config('factos.getfacs.timeout', 75));
        $apiKey = trim((string) config('factos.getfacs.api_key', ''));

        $request = Http::timeout($timeout)->acceptJson();

        if ($apiKey !== '') {
            $request = $request->withHeaders([
                'X-API-KEY' => $apiKey,
            ]);
        }

        return $request;
    }

    /**
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    protected function normalizeLookupError(int $upstreamStatus, array $json, string $rawBody): array
    {
        $errorCode = $this->extractErrorCode($json, $upstreamStatus);
        $message = $this->extractErrorMessage($json);

        if ($message === '') {
            $message = match ($errorCode) {
                'invalid_credentials' => 'Las credenciales SOL de la empresa son inválidas.',
                'captcha_required' => 'SUNAT requiere verificación captcha para continuar.',
                'not_found' => 'No se encontró el comprobante solicitado en SUNAT.',
                'busy' => 'El servicio de SUNAT está ocupado o alcanzó el límite de solicitudes.',
                'sunat_unavailable' => 'El servicio de SUNAT no está disponible temporalmente.',
                default => trim($rawBody) !== '' ? 'Error al consultar comprobante en getfacs.' : 'Error desconocido al consultar comprobante.',
            };
        }

        $preserved = [401, 404, 422, 423, 429, 502];
        if (in_array($upstreamStatus, $preserved, true)) {
            $httpStatus = $upstreamStatus;
        } else {
            $httpStatus = match ($errorCode) {
                'invalid_credentials' => 401,
                'not_found' => 404,
                'captcha_required' => 423,
                'busy' => 429,
                'sunat_unavailable' => 502,
                default => $upstreamStatus >= 500 ? 502 : 422,
            };
        }

        return [
            'http_status' => $httpStatus,
            'status' => 'error',
            'error_code' => $errorCode,
            'message' => $message,
        ];
    }

    /**
     * @param  array<string, mixed>  $json
     */
    protected function extractErrorCode(array $json, int $status): string
    {
        $candidates = [
            $json['error_code'] ?? null,
            $json['code'] ?? null,
            is_array($json['detail'] ?? null) ? ($json['detail']['error_code'] ?? $json['detail']['code'] ?? null) : null,
            is_array($json['error'] ?? null) ? ($json['error']['code'] ?? null) : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return match ($status) {
            401 => 'invalid_credentials',
            404 => 'not_found',
            423 => 'captcha_required',
            429 => 'busy',
            502, 503, 504 => 'sunat_unavailable',
            default => 'lookup_error',
        };
    }

    /**
     * @param  array<string, mixed>  $json
     */
    protected function extractErrorMessage(array $json): string
    {
        $candidates = [
            $json['message'] ?? null,
            is_string($json['detail'] ?? null) ? $json['detail'] : null,
            is_array($json['detail'] ?? null) ? ($json['detail']['message'] ?? null) : null,
            is_array($json['error'] ?? null) ? ($json['error']['message'] ?? null) : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }

    protected function decodeRawContent(string $content, bool $isBase64): string
    {
        $trimmed = trim($content);
        if ($trimmed === '') {
            throw new InvalidArgumentException('El contenido del archivo está vacío.');
        }

        if (! $isBase64) {
            return $content;
        }

        // Support optional data URI prefix (e.g., data:application/xml;base64,...)
        if (str_starts_with($trimmed, 'data:') && str_contains($trimmed, ';base64,')) {
            $parts = explode(';base64,', $trimmed, 2);
            $trimmed = $parts[1];
        }

        $normalized = (string) preg_replace('/\s+/', '', $trimmed);
        $decoded = base64_decode($normalized, true);

        if ($decoded === false || $decoded === '') {
            throw new InvalidArgumentException('El contenido base64 proporcionado no es válido.');
        }

        return $decoded;
    }

    protected function extractXmlFromBinary(string $raw): string
    {
        if (! str_starts_with($raw, "PK\x03\x04")) {
            return $raw;
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'getfacs_zip_');
        if ($tmpFile === false) {
            throw new InvalidArgumentException('No se pudo crear archivo temporal para leer el ZIP.');
        }

        try {
            if (file_put_contents($tmpFile, $raw) === false) {
                throw new InvalidArgumentException('No se pudo escribir el contenido del archivo ZIP.');
            }

            $zip = new ZipArchive;
            if ($zip->open($tmpFile) !== true) {
                throw new InvalidArgumentException('El archivo ZIP está corrupto o no se puede abrir.');
            }

            try {
                $fallbackXml = null;

                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    if ($name === '' || str_starts_with($name, '__MACOSX/') || str_ends_with($name, '/')) {
                        continue;
                    }

                    if (! str_ends_with(strtolower($name), '.xml')) {
                        continue;
                    }

                    $entry = $zip->getFromIndex($i);
                    if (! is_string($entry) || trim($entry) === '') {
                        continue;
                    }

                    $basename = basename($name);
                    if (! str_starts_with(strtoupper($basename), 'R-')) {
                        return $entry;
                    }

                    $fallbackXml ??= $entry;
                }

                if ($fallbackXml !== null) {
                    return $fallbackXml;
                }

                throw new InvalidArgumentException('El archivo ZIP no contiene ningún comprobante XML.');
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * @return array{doc_type: string, doc_number: string, name: string, trade_name: ?string, address: ?string}
     */
    protected function extractParty(?SimpleXMLElement $partyWrapper, string $cbcNs, string $cacNs): array
    {
        if (! $partyWrapper instanceof SimpleXMLElement) {
            return [
                'doc_type' => '',
                'doc_number' => '',
                'name' => '',
                'trade_name' => null,
                'address' => null,
            ];
        }

        $wrapperCac = $partyWrapper->children($cacNs);
        $party = $wrapperCac->Party ?? null;
        if (! $party instanceof SimpleXMLElement || $party->count() === 0) {
            return [
                'doc_type' => '',
                'doc_number' => '',
                'name' => '',
                'trade_name' => null,
                'address' => null,
            ];
        }

        $partyCac = $party->children($cacNs);
        $partyIdNode = $partyCac->PartyIdentification?->children($cbcNs)->ID ?? null;
        $docNumber = $partyIdNode instanceof SimpleXMLElement ? trim((string) $partyIdNode) : '';
        $docType = $partyIdNode instanceof SimpleXMLElement ? trim((string) ($partyIdNode['schemeID'] ?? '')) : '';

        $tradeNameNode = $partyCac->PartyName?->children($cbcNs)->Name ?? null;
        $tradeName = $tradeNameNode instanceof SimpleXMLElement ? trim((string) $tradeNameNode) : '';

        $legalEntity = $partyCac->PartyLegalEntity ?? null;
        $legalName = '';
        $address = '';

        if ($legalEntity instanceof SimpleXMLElement && $legalEntity->count() > 0) {
            $legalCbc = $legalEntity->children($cbcNs);
            $legalCac = $legalEntity->children($cacNs);
            $legalName = trim((string) ($legalCbc->RegistrationName ?? ''));

            $regAddress = $legalCac->RegistrationAddress ?? null;
            if ($regAddress instanceof SimpleXMLElement && $regAddress->count() > 0) {
                $addrLine = $regAddress->children($cacNs)->AddressLine?->children($cbcNs)->Line ?? null;
                $address = $addrLine instanceof SimpleXMLElement ? trim((string) $addrLine) : '';
            }
        }

        return [
            'doc_type' => $docType !== '' ? $docType : ($docNumber !== '' && strlen($docNumber) === 11 ? '6' : '1'),
            'doc_number' => $docNumber,
            'name' => $legalName !== '' ? $legalName : $tradeName,
            'trade_name' => $tradeName !== '' ? $tradeName : null,
            'address' => ($address !== '' && $address !== '-') ? $address : null,
        ];
    }

    /**
     * @return array{form: ?string, pending_amount: float, due_date: ?string, installments: list<array{id: string, amount: float, due_date: ?string}>}
     */
    protected function extractPaymentTerms(?SimpleXMLElement $paymentTermsNodes, string $cbcNs): array
    {
        $form = null;
        $pendingAmount = 0.0;
        $dueDate = null;
        $installments = [];

        if (! $paymentTermsNodes instanceof SimpleXMLElement) {
            return [
                'form' => null,
                'pending_amount' => 0.0,
                'due_date' => null,
                'installments' => [],
            ];
        }

        foreach ($paymentTermsNodes as $term) {
            $termCbc = $term->children($cbcNs);
            $meansId = trim((string) ($termCbc->PaymentMeansID ?? ''));
            $amount = (float) ($termCbc->Amount ?? 0);
            $termDueDate = trim((string) ($termCbc->PaymentDueDate ?? '')) ?: null;

            if (strcasecmp($meansId, 'Contado') === 0 || strcasecmp($meansId, 'Credito') === 0) {
                $form = $meansId;
                if ($amount > 0) {
                    $pendingAmount = $amount;
                }
            } elseif ($meansId !== '') {
                $installments[] = [
                    'id' => $meansId,
                    'amount' => $amount,
                    'due_date' => $termDueDate,
                ];
                if ($termDueDate !== null) {
                    $dueDate = $termDueDate;
                }
            }
        }

        return [
            'form' => $form,
            'pending_amount' => round($pendingAmount, 6),
            'due_date' => $dueDate,
            'installments' => $installments,
        ];
    }

    /**
     * @return array{
     *     taxable_base: float,
     *     igv: float,
     *     exonerated: float,
     *     unaffected: float,
     *     free: float,
     *     other_taxes: float,
     *     line_extension_amount: float,
     *     tax_inclusive_amount: float,
     *     total: float
     * }
     */
    protected function extractTotals(SimpleXMLElement $cac, string $rootName, string $cbcNs, string $cacNs): array
    {
        $taxableBase = 0.0;
        $igv = 0.0;
        $exonerated = 0.0;
        $unaffected = 0.0;
        $free = 0.0;
        $otherTaxes = 0.0;
        $totalTaxAmount = 0.0;

        if (isset($cac->TaxTotal)) {
            foreach ($cac->TaxTotal as $taxTotal) {
                $taxTotalCbc = $taxTotal->children($cbcNs);
                $taxTotalCac = $taxTotal->children($cacNs);
                $totalTaxAmount += (float) ($taxTotalCbc->TaxAmount ?? 0);

                foreach ($taxTotalCac->TaxSubtotal as $subtotal) {
                    $subCbc = $subtotal->children($cbcNs);
                    $subCac = $subtotal->children($cacNs);

                    $taxable = (float) ($subCbc->TaxableAmount ?? 0);
                    $taxAmount = (float) ($subCbc->TaxAmount ?? 0);
                    $schemeId = trim((string) ($subCac->TaxCategory?->children($cacNs)->TaxScheme?->children($cbcNs)->ID ?? ''));

                    match ($schemeId) {
                        '1000' => [
                            $taxableBase += $taxable,
                            $igv += $taxAmount,
                        ],
                        '9997' => $exonerated += $taxable,
                        '9998' => $unaffected += $taxable,
                        '9996' => $free += $taxable,
                        '2000', '7152', '9999' => $otherTaxes += $taxAmount,
                        default => $otherTaxes += $taxAmount,
                    };
                }
            }
        }

        $monetaryNode = $rootName === 'DebitNote'
            ? ($cac->RequestedMonetaryTotal ?? $cac->LegalMonetaryTotal ?? null)
            : ($cac->LegalMonetaryTotal ?? null);

        $lineExtension = 0.0;
        $taxInclusive = 0.0;
        $payable = 0.0;

        if ($monetaryNode instanceof SimpleXMLElement && $monetaryNode->count() > 0) {
            $monetaryCbc = $monetaryNode->children($cbcNs);
            $lineExtension = (float) ($monetaryCbc->LineExtensionAmount ?? 0);
            $taxInclusive = (float) ($monetaryCbc->TaxInclusiveAmount ?? 0);
            $payable = (float) ($monetaryCbc->PayableAmount ?? 0);
        }

        if ($igv === 0.0 && $totalTaxAmount > 0 && $otherTaxes === 0.0) {
            $igv = $totalTaxAmount;
        }

        if ($taxableBase === 0.0 && $igv > 0 && $lineExtension > 0) {
            $taxableBase = $lineExtension;
        }

        $total = $payable > 0 ? $payable : ($taxInclusive > 0 ? $taxInclusive : round($lineExtension + $totalTaxAmount, 2));

        return [
            'taxable_base' => round($taxableBase, 6),
            'igv' => round($igv, 6),
            'exonerated' => round($exonerated, 6),
            'unaffected' => round($unaffected, 6),
            'free' => round($free, 6),
            'other_taxes' => round($otherTaxes, 6),
            'line_extension_amount' => round($lineExtension, 6),
            'tax_inclusive_amount' => round($taxInclusive > 0 ? $taxInclusive : $total, 6),
            'total' => round($total, 6),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function extractLines(SimpleXMLElement $cac, string $rootName, string $cbcNs, string $cacNs): array
    {
        [$lineTag, $qtyTag] = match ($rootName) {
            'CreditNote' => ['CreditNoteLine', 'CreditedQuantity'],
            'DebitNote' => ['DebitNoteLine', 'DebitedQuantity'],
            default => ['InvoiceLine', 'InvoicedQuantity'],
        };

        $lines = $cac->{$lineTag} ?? null;
        if (! $lines instanceof SimpleXMLElement) {
            return [];
        }

        $items = [];

        foreach ($lines as $line) {
            $lineCbc = $line->children($cbcNs);
            $lineCac = $line->children($cacNs);

            $qtyNode = $lineCbc->{$qtyTag} ?? null;
            $quantity = $qtyNode instanceof SimpleXMLElement ? (float) $qtyNode : 0.0;
            $unitCode = $qtyNode instanceof SimpleXMLElement ? (trim((string) ($qtyNode['unitCode'] ?? '')) ?: 'NIU') : 'NIU';
            $subtotal = (float) ($lineCbc->LineExtensionAmount ?? 0);

            $itemNode = $lineCac->Item ?? null;
            $itemCbc = $itemNode instanceof SimpleXMLElement ? $itemNode->children($cbcNs) : null;
            $itemCac = $itemNode instanceof SimpleXMLElement ? $itemNode->children($cacNs) : null;

            $description = $itemCbc instanceof SimpleXMLElement ? trim((string) ($itemCbc->Description ?? '')) : '';
            $code = $itemCac instanceof SimpleXMLElement
                ? trim((string) ($itemCac->SellersItemIdentification?->children($cbcNs)->ID ?? ''))
                : '';

            $unitValue = (float) ($lineCac->Price?->children($cbcNs)->PriceAmount ?? 0);

            $altPrice = $lineCac->PricingReference?->children($cacNs)->AlternativeConditionPrice ?? null;
            $unitPrice = $unitValue;
            $priceTypeCode = '01';
            if ($altPrice instanceof SimpleXMLElement && $altPrice->count() > 0) {
                $altCbc = $altPrice->children($cbcNs);
                $unitPrice = (float) ($altCbc->PriceAmount ?? $unitValue);
                $priceTypeCode = trim((string) ($altCbc->PriceTypeCode ?? '')) ?: '01';
            }

            $lineTaxTotal = $lineCac->TaxTotal ?? null;
            $lineIgv = 0.0;
            $igvPercent = 18.0;
            $affectationType = '10';

            if ($lineTaxTotal instanceof SimpleXMLElement && $lineTaxTotal->count() > 0) {
                $lineTaxCbc = $lineTaxTotal->children($cbcNs);
                $lineTaxCac = $lineTaxTotal->children($cacNs);
                $lineIgv = (float) ($lineTaxCbc->TaxAmount ?? 0);

                $taxSubtotal = $lineTaxCac->TaxSubtotal ?? null;
                if ($taxSubtotal instanceof SimpleXMLElement && $taxSubtotal->count() > 0) {
                    $taxCat = $taxSubtotal->children($cacNs)->TaxCategory ?? null;
                    if ($taxCat instanceof SimpleXMLElement && $taxCat->count() > 0) {
                        $taxCatCbc = $taxCat->children($cbcNs);
                        $affectationType = trim((string) ($taxCatCbc->TaxExemptionReasonCode ?? '')) ?: '10';
                        if (isset($taxCatCbc->Percent)) {
                            $igvPercent = (float) $taxCatCbc->Percent;
                        }
                    }
                }
            }

            $lineTotal = $priceTypeCode === '02'
                ? 0.0
                : round($subtotal + $lineIgv, 6);

            $items[] = [
                'id' => trim((string) ($lineCbc->ID ?? '')),
                'code' => $code !== '' ? $code : null,
                'description' => $description,
                'quantity' => round($quantity, 6),
                'unit_code' => $unitCode,
                'unit_value' => round($unitValue, 6),
                'unit_price' => round($unitPrice, 6),
                'price_type_code' => $priceTypeCode,
                'affectation_type' => $affectationType,
                'igv_percent' => $igvPercent,
                'subtotal' => round($subtotal, 6),
                'igv' => round($lineIgv, 6),
                'total' => $lineTotal,
            ];
        }

        return $items;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function extractReferenceDocument(SimpleXMLElement $cac, string $cbcNs, string $cacNs): ?array
    {
        $discrepancy = $cac->DiscrepancyResponse ?? null;
        $billingRef = $cac->BillingReference?->children($cacNs)->InvoiceDocumentReference ?? null;

        if (! ($discrepancy instanceof SimpleXMLElement && $discrepancy->count() > 0)
            && ! ($billingRef instanceof SimpleXMLElement && $billingRef->count() > 0)) {
            return null;
        }

        $discCbc = ($discrepancy instanceof SimpleXMLElement && $discrepancy->count() > 0)
            ? $discrepancy->children($cbcNs)
            : null;
        $refCbc = ($billingRef instanceof SimpleXMLElement && $billingRef->count() > 0)
            ? $billingRef->children($cbcNs)
            : null;

        $documentId = $refCbc instanceof SimpleXMLElement ? trim((string) ($refCbc->ID ?? '')) : '';
        if ($documentId === '' && $discCbc instanceof SimpleXMLElement) {
            $documentId = trim((string) ($discCbc->ReferenceID ?? ''));
        }

        return [
            'document_id' => $documentId,
            'type_code' => $refCbc instanceof SimpleXMLElement ? (trim((string) ($refCbc->DocumentTypeCode ?? '')) ?: null) : null,
            'response_code' => $discCbc instanceof SimpleXMLElement ? (trim((string) ($discCbc->ResponseCode ?? '')) ?: null) : null,
            'description' => $discCbc instanceof SimpleXMLElement ? (trim((string) ($discCbc->Description ?? '')) ?: null) : null,
        ];
    }
}
