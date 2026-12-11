<?php

namespace App\Services\Greenter;

use App\Models\Company;
use App\Models\Despatch;
use App\Models\Document;
use App\Services\Greenter\Ws\SunatSoapClient;
use App\Services\InternLogService;
use DOMDocument;
use Greenter\Api;
use Greenter\Factory\XmlBuilderResolver;
use Greenter\Model\Response\BillResult;
use Greenter\Model\Response\StatusResult;
use Greenter\Model\Response\SummaryResult;
use Greenter\Model\Sale\Note;
use Greenter\Model\Summary\Summary;
use Greenter\Model\Voided\Voided;
use Greenter\Report\XmlUtils;
use Greenter\See;
use Greenter\Ws\Services\BillSender;
use Greenter\Ws\Services\ExtService;
use Greenter\Ws\Services\SummarySender;
use Greenter\Ws\Services\SunatEndpoints;
use Greenter\XMLSecLibs\Sunat\SignedXml;
use Illuminate\Support\Facades\File;
use RuntimeException;

class GreenterService
{
    public function __construct(
        protected CertificateService $certificateService,
        protected ?GreenterInvoiceBuilder $invoiceBuilder = null,
        protected ?GreenterNoteBuilder $noteBuilder = null,
        protected ?GreenterDespatchBuilder $despatchBuilder = null,
        protected ?GreenterTransportistDespatchBuilder $transportistDespatchBuilder = null,
        protected ?GreenterVoidedBuilder $voidedBuilder = null,
    ) {
        $this->invoiceBuilder = $invoiceBuilder ?? new GreenterInvoiceBuilder;
        $this->noteBuilder = $noteBuilder ?? new GreenterNoteBuilder;
        $this->despatchBuilder = $despatchBuilder ?? new GreenterDespatchBuilder;
        $this->transportistDespatchBuilder = $transportistDespatchBuilder ?? new GreenterTransportistDespatchBuilder;
        $this->voidedBuilder = $voidedBuilder ?? new GreenterVoidedBuilder;
    }

    public function getSee(Company $company, ?bool $isProduction = null): See
    {
        $see = new See;
        $cacheDir = storage_path('framework/cache/greenter');
        if (! File::isDirectory($cacheDir)) {
            File::makeDirectory($cacheDir, 0755, true);
        }
        $see->setCachePath($cacheDir);

        $certPem = $this->certificateService->getCertificatePem($company);
        $see->setCertificate($certPem);

        $isProd = ($isProduction !== null) ? ($company->is_production && $isProduction) : (bool) $company->is_production;

        $endpoint = $isProd
            ? SunatEndpoints::FE_PRODUCCION
            : SunatEndpoints::FE_BETA;
        $see->setService($endpoint);

        if ($isProd) {
            $see->setClaveSOL(
                $company->ruc,
                $company->sol_user,
                $company->sol_pass
            );
        } else {
            $user = ($company->is_production || empty($company->sol_user)) ? 'MODDATOS' : $company->sol_user;
            $pass = ($company->is_production || empty($company->sol_pass)) ? 'moddatos' : $company->sol_pass;
            $see->setClaveSOL(
                $company->ruc,
                $user,
                $pass
            );
        }

        return $see;
    }

    /**
     * Build and sign a sales document (Invoice, Boleta, Nota de Crédito, Nota de Débito).
     *
     * @return array{xml: string, hash: string, xml_path: ?string}
     */
    public function signDocument(Document $document): array
    {
        $start = hrtime(true);
        $saleModel = ($document->isCreditNote() || $document->isDebitNote())
            ? $this->noteBuilder->build($document)
            : $this->invoiceBuilder->build($document);

        $observations = trim((string) ($document->observations ?? ''));
        if ($saleModel instanceof Note && $observations !== '') {
            $cacheDir = storage_path('framework/cache/greenter');
            if (! File::isDirectory($cacheDir)) {
                File::makeDirectory($cacheDir, 0755, true);
            }

            $buildResolver = new XmlBuilderResolver(['autoescape' => false, 'cache' => $cacheDir]);
            $unsignedXml = (string) $buildResolver->find($saleModel::class)->build($saleModel);
            $unsignedXml = $this->injectNoteObservationXml($unsignedXml, $observations);

            $certPem = $this->certificateService->getCertificatePem($document->company);
            $signer = new SignedXml;
            $signer->setCertificate($certPem);
            $xml = (string) $signer->signXml($unsignedXml);
        } else {
            $see = $this->getSee($document->company, $document->is_production);
            $xml = (string) $see->getXmlSigned($saleModel);
        }

        $xmlUtils = new XmlUtils;
        $hash = (string) $xmlUtils->getHashSign($xml);

        InternLogService::log([
            'level' => 'info',
            'channel' => 'xml',
            'event' => 'xml.sign_document',
            'message' => "XML firmado para comprobante {$document->getDocumentNumber()}.",
            'company_id' => $document->company_id,
            'document_number' => $document->getDocumentNumber(),
            'duration_ms' => (hrtime(true) - $start) / 1_000_000,
            'context' => [
                'type_code' => $document->type_code,
                'hash' => $hash,
                'xml_length' => strlen($xml),
            ],
        ]);

        return [
            'xml' => $xml,
            'hash' => $hash,
            'xml_path' => null,
        ];
    }

    /**
     * Build and sign a Guía de Remisión Electrónica (Despatch 09 or 31).
     *
     * @return array{xml: string, hash: string, xml_path: ?string}
     */
    public function signDespatch(Despatch $despatch): array
    {
        $start = hrtime(true);

        if ($despatch->type_code === '31') {
            $unsignedXml = $this->transportistDespatchBuilder->buildXml($despatch);
            $certPem = $this->certificateService->getCertificatePem($despatch->company);
            $signer = new SignedXml;
            $signer->setCertificate($certPem);
            $xml = (string) $signer->signXml($unsignedXml);
        } else {
            $greenterDespatch = $this->despatchBuilder->build($despatch);
            $see = $this->getSee($despatch->company, $despatch->is_production);
            $xml = (string) $see->getXmlSigned($greenterDespatch);
        }

        $xmlUtils = new XmlUtils;
        $hash = (string) $xmlUtils->getHashSign($xml);

        InternLogService::log([
            'level' => 'info',
            'channel' => 'xml',
            'event' => 'xml.sign_despatch',
            'message' => "XML firmado para guía {$despatch->getDocumentNumber()}.",
            'company_id' => $despatch->company_id,
            'document_number' => $despatch->getDocumentNumber(),
            'duration_ms' => (hrtime(true) - $start) / 1_000_000,
            'context' => [
                'type_code' => $despatch->type_code,
                'hash' => $hash,
                'xml_length' => strlen($xml),
            ],
        ]);

        return [
            'xml' => $xml,
            'hash' => $hash,
            'xml_path' => null,
        ];
    }

    /**
     * Send already signed XML directly to SUNAT without re-signing (Idempotency).
     */
    public function sendSignedXml(Document|Despatch $model, string $signedXml): BillResult
    {
        $start = hrtime(true);
        $company = $model->company;
        $isProd = $company->is_production && $model->is_production;

        $endpoint = $isProd
            ? ($model instanceof Despatch ? SunatEndpoints::GUIA_PRODUCCION : SunatEndpoints::FE_PRODUCCION)
            : ($model instanceof Despatch ? SunatEndpoints::GUIA_BETA : SunatEndpoints::FE_BETA);

        $soapClient = $this->createSoapClient($company, $endpoint, (bool) $model->is_production);

        $sender = new BillSender;
        $sender->setClient($soapClient);

        $filename = $model->getSunatFileName();

        /** @var BillResult $result */
        $result = $sender->send($filename, $signedXml);

        $cdrCode = $result->getCdrResponse()?->getCode();
        $errCode = $result->getError()?->getCode();
        InternLogService::log([
            'level' => $result->isSuccess() ? 'info' : 'warning',
            'channel' => 'sunat',
            'event' => 'sunat.send_bill',
            'message' => $result->isSuccess()
                ? "Envío SOAP a SUNAT completado para {$model->getDocumentNumber()} (CDR: ".($cdrCode ?? 'N/A').').'
                : "Error SOAP de SUNAT para {$model->getDocumentNumber()}: ".($result->getError()?->getMessage() ?? 'Error'),
            'company_id' => $model->company_id,
            'document_number' => $model->getDocumentNumber(),
            'duration_ms' => (hrtime(true) - $start) / 1_000_000,
            'context' => [
                'is_production' => $isProd,
                'success' => $result->isSuccess(),
                'cdr_code' => $cdrCode,
                'error_code' => $errCode,
                'error_message' => $result->getError()?->getMessage(),
            ],
        ]);

        return $result;
    }

    public function getSeeApi(Company $company, ?bool $isProduction = null): Api
    {
        $isProd = ($isProduction !== null) ? ($company->is_production && $isProduction) : (bool) $company->is_production;

        $endpoints = $isProd
            ? [
                'auth' => 'https://api-seguridad.sunat.gob.pe/v1',
                'cpe' => 'https://api-cpe.sunat.gob.pe/v1',
            ]
            : [
                'auth' => 'https://gre-test.nubefact.com/v1',
                'cpe' => 'https://gre-test.nubefact.com/v1',
            ];

        $api = new Api($endpoints);

        $certPem = $this->certificateService->getCertificatePem($company);
        $api->setCertificate($certPem);

        if ($isProd) {
            if (empty(trim((string) $company->client_id)) || empty(trim((string) $company->client_secret))) {
                throw new RuntimeException(
                    "La empresa {$company->ruc} no tiene configuradas las credenciales GRE API (client_id / client_secret) para producción."
                );
            }
            $api->setClaveSOL(
                $company->ruc,
                $company->sol_user,
                $company->sol_pass
            );
            $clientId = (string) $company->client_id;
            $clientSecret = (string) $company->client_secret;
        } else {
            $user = ($company->is_production || empty($company->sol_user)) ? 'MODDATOS' : $company->sol_user;
            $rawPass = ($company->is_production || empty($company->sol_pass)) ? 'MODDATOS' : $company->sol_pass;
            $pass = strtolower($rawPass) === 'moddatos' ? 'MODDATOS' : $rawPass;
            $api->setClaveSOL(
                $company->ruc,
                $user,
                $pass
            );
            $clientId = ($company->is_production || empty($company->client_id))
                ? 'test-85e5b0ae-255c-4891-a595-0b98c65c9854'
                : $company->client_id;
            $clientSecret = ($company->is_production || empty($company->client_secret))
                ? 'test-Hty/M6QshYvPgItX2P0+Kw=='
                : $company->client_secret;
        }

        $api->setApiCredentials($clientId, $clientSecret);

        return $api;
    }

    /**
     * Send signed Despatch XML to SUNAT via GRE REST API.
     */
    public function sendSignedDespatchXml(Despatch $despatch, string $signedXml): SummaryResult
    {
        $start = hrtime(true);
        $api = $this->getSeeApi($despatch->company, $despatch->is_production);
        $filename = $despatch->getSunatFileName();

        /** @var SummaryResult $result */
        $result = $api->sendXml($filename, $signedXml);

        InternLogService::log([
            'level' => $result->isSuccess() ? 'info' : 'warning',
            'channel' => 'sunat',
            'event' => 'sunat.send_despatch',
            'message' => $result->isSuccess()
                ? "GRE enviada a SUNAT para {$despatch->getDocumentNumber()} (ticket: ".($result->getTicket() ?? 'N/A').').'
                : "Error GRE REST API para {$despatch->getDocumentNumber()}: ".($result->getError()?->getMessage() ?? 'Error'),
            'company_id' => $despatch->company_id,
            'document_number' => $despatch->getDocumentNumber(),
            'duration_ms' => (hrtime(true) - $start) / 1_000_000,
            'context' => [
                'type_code' => $despatch->type_code,
                'is_production' => (bool) ($despatch->company->is_production && $despatch->is_production),
                'success' => $result->isSuccess(),
                'ticket' => $result->getTicket(),
                'error_code' => $result->getError()?->getCode(),
                'error_message' => $result->getError()?->getMessage(),
            ],
        ]);

        return $result;
    }

    /**
     * Check status of a ticket issued by SUNAT for Despatch via GRE REST API.
     */
    public function checkDespatchTicketStatus(Company $company, string $ticket, ?bool $isProduction = null): StatusResult
    {
        $start = hrtime(true);
        $api = $this->getSeeApi($company, $isProduction);
        $result = $api->getStatus($ticket);

        InternLogService::log([
            'level' => $result->isSuccess() ? 'info' : 'warning',
            'channel' => 'sunat',
            'event' => 'sunat.check_despatch_ticket',
            'message' => "Consulta de ticket GRE {$ticket}: code=".(string) ($result->getCdrResponse()?->getCode() ?? $result->getCode()),
            'company_id' => $company->id,
            'duration_ms' => (hrtime(true) - $start) / 1_000_000,
            'context' => [
                'ticket' => $ticket,
                'success' => $result->isSuccess(),
                'code' => $result->getCode(),
                'cdr_code' => $result->getCdrResponse()?->getCode(),
                'error_code' => $result->getError()?->getCode(),
                'error_message' => $result->getError()?->getMessage(),
            ],
        ]);

        return $result;
    }

    /**
     * Sign and send a voiding communication (RA - Voided or RC - Summary) without re-signing.
     *
     * @return array{result: SummaryResult, xml: string, xml_path: ?string}
     */
    public function sendVoiding(Document $document, string $reason, int $correlative): array
    {
        $start = hrtime(true);
        $company = $document->company;
        $see = $this->getSee($company, $document->is_production);

        $isFacturaOrNote = $document->isInvoice() || ($document->series[0] === 'F');

        /** @var Voided|Summary $voidModel */
        $voidModel = $isFacturaOrNote
            ? $this->voidedBuilder->buildVoided($document, $reason, $correlative)
            : $this->voidedBuilder->buildSummaryVoid($document, $reason, $correlative);

        $xml = (string) $see->getXmlSigned($voidModel);

        $isProd = $company->is_production && $document->is_production;
        $endpoint = $isProd ? SunatEndpoints::FE_PRODUCCION : SunatEndpoints::FE_BETA;
        $soapClient = $this->createSoapClient($company, $endpoint, (bool) $document->is_production);

        $sender = new SummarySender;
        $sender->setClient($soapClient);

        /** @var SummaryResult $result */
        $result = $sender->send($voidModel->getName(), $xml);

        InternLogService::log([
            'level' => $result->isSuccess() ? 'info' : 'warning',
            'channel' => 'sunat',
            'event' => 'sunat.send_voiding',
            'message' => $result->isSuccess()
                ? "Comunicación de baja enviada para {$document->getDocumentNumber()} (ticket: ".($result->getTicket() ?? 'N/A').').'
                : "Error al enviar baja de {$document->getDocumentNumber()}: ".($result->getError()?->getMessage() ?? 'Error'),
            'company_id' => $company->id,
            'document_number' => $document->getDocumentNumber(),
            'duration_ms' => (hrtime(true) - $start) / 1_000_000,
            'context' => [
                'void_name' => $voidModel->getName(),
                'correlative' => $correlative,
                'success' => $result->isSuccess(),
                'ticket' => $result->getTicket(),
                'error_code' => $result->getError()?->getCode(),
                'error_message' => $result->getError()?->getMessage(),
            ],
        ]);

        return [
            'result' => $result,
            'xml' => $xml,
            'xml_path' => null,
        ];
    }

    /**
     * Check status of a ticket issued by SUNAT (for RA or RC).
     */
    public function checkTicketStatus(Company $company, string $ticket, ?bool $isProduction = null): StatusResult
    {
        $start = hrtime(true);
        $isProd = ($isProduction !== null) ? ($company->is_production && $isProduction) : (bool) $company->is_production;

        $endpoint = $isProd
            ? SunatEndpoints::FE_PRODUCCION
            : SunatEndpoints::FE_BETA;

        $soapClient = $this->createSoapClient($company, $endpoint, $isProduction);

        $sender = new ExtService;
        $sender->setClient($soapClient);

        $result = $sender->getStatus($ticket);

        InternLogService::log([
            'level' => $result->isSuccess() ? 'info' : 'warning',
            'channel' => 'sunat',
            'event' => 'sunat.check_ticket',
            'message' => "Consulta de ticket RA/RC {$ticket}: code=".(string) ($result->getCdrResponse()?->getCode() ?? $result->getCode()),
            'company_id' => $company->id,
            'duration_ms' => (hrtime(true) - $start) / 1_000_000,
            'context' => [
                'ticket' => $ticket,
                'is_production' => $isProd,
                'success' => $result->isSuccess(),
                'code' => $result->getCode(),
                'cdr_code' => $result->getCdrResponse()?->getCode(),
                'error_code' => $result->getError()?->getCode(),
                'error_message' => $result->getError()?->getMessage(),
            ],
        ]);

        return $result;
    }

    private function createSoapClient(Company $company, string $endpoint, ?bool $isProduction = null): SunatSoapClient
    {
        $isProd = ($isProduction !== null) ? ($company->is_production && $isProduction) : (bool) $company->is_production;

        $soapClient = new SunatSoapClient;
        $soapClient->setService($endpoint);

        if ($isProd) {
            $soapClient->setCredentials(
                $company->ruc.$company->sol_user,
                $company->sol_pass
            );
        } else {
            $user = ($company->is_production || empty($company->sol_user)) ? 'MODDATOS' : $company->sol_user;
            $pass = ($company->is_production || empty($company->sol_pass)) ? 'moddatos' : $company->sol_pass;
            $soapClient->setCredentials(
                $company->ruc.$user,
                $pass
            );
        }

        return $soapClient;
    }

    /**
     * Save CDR ZIP (no longer persisted to disk; stored in DB cdr_content).
     */
    public function saveCdr(Document|Despatch $model, string $cdrZipContent, bool $isVoid = false): ?string
    {
        return null;
    }

    /**
     * Generate storage path for tenant documents:
     * storage/app/tenants/{ruc}/{year}/{month}/{tipo-serie-correlativo}.ext
     */
    public function getDocumentStoragePath(Document $document, string $extension, bool $isCdr = false, bool $isVoid = false): string
    {
        $company = $document->company;
        $year = $document->issue_date->format('Y');
        $month = $document->issue_date->format('m');
        $baseName = sprintf('%s-%s-%s', $document->type_code, $document->series, $document->correlative);
        $filename = $isCdr
            ? sprintf('R-%s.%s', $baseName, $extension)
            : sprintf('%s.%s', $baseName, $extension);

        if ($isVoid) {
            $filename = 'VOID-'.$filename;
        }

        return sprintf('tenants/%s/%s/%s/%s', $company->ruc, $year, $month, $filename);
    }

    public function getDespatchStoragePath(Despatch $despatch, string $extension, bool $isCdr = false, bool $isVoid = false): string
    {
        $company = $despatch->company;
        $year = $despatch->issue_date->format('Y');
        $month = $despatch->issue_date->format('m');
        $baseName = sprintf('%s-%s-%s', $despatch->type_code, $despatch->series, $despatch->correlative);
        $filename = $isCdr
            ? sprintf('R-%s.%s', $baseName, $extension)
            : sprintf('%s.%s', $baseName, $extension);

        if ($isVoid) {
            $filename = 'VOID-'.$filename;
        }

        return sprintf('tenants/%s/%s/%s/despatches/%s', $company->ruc, $year, $month, $filename);
    }

    private function injectNoteObservationXml(string $unsignedXml, string $observations): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $observations) ?? $observations;
        $sanitized = trim(str_replace(']]>', ']] >', $clean));
        if ($sanitized === '') {
            return $unsignedXml;
        }

        $dom = new DOMDocument;
        $dom->loadXML($unsignedXml);

        $currencyNode = $dom->getElementsByTagNameNS(
            'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
            'DocumentCurrencyCode'
        )->item(0);

        if ($currencyNode && $currencyNode->parentNode) {
            $noteEl = $dom->createElement('cbc:Note');
            $noteEl->appendChild($dom->createCDATASection($sanitized));
            $currencyNode->parentNode->insertBefore($noteEl, $currencyNode);
        }

        return (string) $dom->saveXML();
    }
}
