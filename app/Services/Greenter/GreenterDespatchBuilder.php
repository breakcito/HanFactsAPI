<?php

namespace App\Services\Greenter;

use App\Models\Despatch;
use DateTime;
use DateTimeZone;
use Greenter\Model\Client\Client as GreenterClient;
use Greenter\Model\Company\Address as GreenterAddress;
use Greenter\Model\Company\Company as GreenterCompany;
use Greenter\Model\Despatch\AdditionalDoc;
use Greenter\Model\Despatch\Despatch as GreenterDespatch;
use Greenter\Model\Despatch\DespatchDetail;
use Greenter\Model\Despatch\Direction;
use Greenter\Model\Despatch\Driver;
use Greenter\Model\Despatch\Shipment;
use Greenter\Model\Despatch\Transportist;
use Greenter\Model\Despatch\Vehicle;

class GreenterDespatchBuilder
{
    public function build(Despatch $despatch): GreenterDespatch
    {
        $company = $despatch->company;
        $cData = $despatch->company_data ?? [];
        $ruc = $cData['ruc'] ?? $company->ruc;
        $businessName = $cData['business_name'] ?? $company->business_name;
        $trademarkName = $cData['trademark_name'] ?? $company->trademark_name ?: $businessName;

        $greenterCompany = (new GreenterCompany)
            ->setRuc($ruc)
            ->setRazonSocial($businessName)
            ->setNombreComercial($trademarkName)
            ->setAddress(
                (new GreenterAddress)
                    ->setUbigueo($cData['ubigeo'] ?? $company->ubigeo ?: '150101')
                    ->setDepartamento($cData['department'] ?? $company->department ?: 'LIMA')
                    ->setProvincia($cData['province'] ?? $company->province ?: 'LIMA')
                    ->setDistrito($cData['district'] ?? $company->district ?: 'LIMA')
                    ->setUrbanizacion('-')
                    ->setDireccion($this->sanitizeXmlText($cData['address'] ?? $company->address ?: 'AV. PRINCIPAL 123'))
                    ->setCodLocal($despatch->establishment_code ?: ($company->establishment_code ?: '0000'))
            );

        $greenterClient = (new GreenterClient)
            ->setTipoDoc($despatch->recipient_doc_type)
            ->setNumDoc($despatch->recipient_doc_number)
            ->setRznSocial($despatch->recipient_name)
            ->setAddress(
                (new GreenterAddress)->setDireccion($this->sanitizeXmlText($despatch->recipient_address ?: '-'))
            );

        $codTraslado = $despatch->transfer_reason;
        $desTraslado = $despatch->transfer_description;

        // En SUNAT GRE 2022 (Error 2554), para los motivos 02 (Compra), 04 (Entre establecimientos) y 07
        // el Destinatario debe ser igual al Remitente. Si el usuario consignó un RUC destinatario distinto
        // en motivo 07 ("Traslado de bienes para transformación"), enviarlo en XML como 13 (Otros) con su descripción.
        if (in_array($codTraslado, ['07', '02'], true) && $despatch->recipient_doc_number !== $ruc) {
            $defaultDesc = $codTraslado === '07'
                ? 'TRASLADO DE BIENES PARA TRANSFORMACION'
                : 'COMPRA DE BIENES';
            $codTraslado = '13';
            $desTraslado = $desTraslado ?: $defaultDesc;
        } elseif ($codTraslado === '13' && empty($desTraslado)) {
            $desTraslado = 'OTROS MOTIVOS DE TRASLADO';
        }

        $tzLima = new DateTimeZone('America/Lima');
        $transferDateObj = new DateTime($despatch->transfer_date->format('Y-m-d'), $tzLima);
        $deliveryDateObj = $despatch->delivery_date
            ? new DateTime($despatch->delivery_date->format('Y-m-d'), $tzLima)
            : $transferDateObj;

        $greExtra = is_array($cData['gre_extra'] ?? null) ? $cData['gre_extra'] : [];

        $partida = new Direction($despatch->origin_ubigeo, $this->sanitizeXmlText($despatch->origin_address));
        if (! empty($greExtra['origin_ruc'])) {
            $partida->setRuc((string) $greExtra['origin_ruc']);
        }
        if (! empty($greExtra['origin_cod_local'])) {
            $partida->setCodLocal((string) $greExtra['origin_cod_local']);
        }

        $llegada = new Direction($despatch->destination_ubigeo, $this->sanitizeXmlText($despatch->destination_address));
        if (! empty($greExtra['destination_ruc'])) {
            $llegada->setRuc((string) $greExtra['destination_ruc']);
        }
        if (! empty($greExtra['destination_cod_local'])) {
            $llegada->setCodLocal((string) $greExtra['destination_cod_local']);
        }

        $envio = (new Shipment)
            ->setCodTraslado($codTraslado)
            ->setModTraslado($despatch->transport_mode)
            ->setFecTraslado($transferDateObj)
            ->setFecEntregaBienes($deliveryDateObj)
            ->setPesoTotal((float) $despatch->total_weight)
            ->setUndPesoTotal($despatch->weight_unit)
            ->setPartida($partida)
            ->setLlegada($llegada);

        $indicators = [];
        if (! empty($greExtra['indicators']) && is_array($greExtra['indicators'])) {
            $indicators = array_values(array_filter(array_map(
                static fn ($ind) => trim((string) $ind),
                $greExtra['indicators']
            ), static fn (string $v) => $v !== ''));
        }

        if ($despatch->packages_count && (int) $despatch->packages_count > 0) {
            $envio->setNumBultos((int) $despatch->packages_count);
        }

        if ($desTraslado) {
            $envio->setDesTraslado($this->sanitizeXmlText($desTraslado));
        }

        // Transporte Público
        if ($despatch->isPublicTransport() && $despatch->carrier_doc_number) {
            $cleanMtc = $despatch->carrier_mtc
                ? trim(preg_replace('/[^A-Z0-9\-]/', '', strtoupper($despatch->carrier_mtc)))
                : '';
            $transp = (new Transportist)
                ->setTipoDoc($despatch->carrier_doc_type ?: '6')
                ->setNumDoc($despatch->carrier_doc_number)
                ->setRznSocial($despatch->carrier_name ?: '-');
            if ($cleanMtc !== '') {
                $transp->setNroMtc($cleanMtc);
            }
            $envio->setTransportista($transp);
        }

        // Vehículo y Conductor (transporte privado, o transporte público con registro de unidad/chofer)
        $hasVehicleOrDriver = ! empty($despatch->vehicle_plate) || ! empty($despatch->driver_doc_number);
        if ($despatch->isPrivateTransport() || ($despatch->isPublicTransport() && $hasVehicleOrDriver)) {
            if ($despatch->isPublicTransport() && ! in_array('SUNAT_Envio_IndicadorVehiculoConductoresTransp', $indicators, true)) {
                $indicators[] = 'SUNAT_Envio_IndicadorVehiculoConductoresTransp';
            }

            if ($despatch->vehicle_plate) {
                $cleanPlate = preg_replace('/[^A-Z0-9]/', '', strtoupper($despatch->vehicle_plate));
                $vehiculo = (new Vehicle)->setPlaca($cleanPlate ?: $despatch->vehicle_plate);
                if ($despatch->vehicle_certificate) {
                    $cleanTuce = trim(preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) $despatch->vehicle_certificate)));
                    if ($cleanTuce !== '') {
                        $vehiculo->setNroCirculacion($cleanTuce);
                    }
                }
                if ($despatch->secondary_vehicle_plate) {
                    $cleanSecPlate = preg_replace('/[^A-Z0-9]/', '', strtoupper($despatch->secondary_vehicle_plate));
                    $vehiculo->setSecundarios([
                        (new Vehicle)->setPlaca($cleanSecPlate ?: $despatch->secondary_vehicle_plate),
                    ]);
                }
                $envio->setVehiculo($vehiculo);
            }

            if ($despatch->driver_doc_number) {
                $fullDriverName = trim($despatch->driver_name ?: 'CONDUCTOR');
                $parts = preg_split('/\s+/', $fullDriverName, 2);
                $firstName = $parts[0] ?? 'CONDUCTOR';
                $lastName = $parts[1] ?? $firstName;
                $driver = (new Driver)
                    ->setTipo('Principal')
                    ->setTipoDoc($despatch->driver_doc_type ?: '1')
                    ->setNroDoc($despatch->driver_doc_number)
                    ->setLicencia($despatch->driver_license ?: '-')
                    ->setNombres($firstName)
                    ->setApellidos($lastName);
                $envio->setChoferes([$driver]);
            }
        }

        if (! empty($indicators)) {
            $envio->setIndicadores(array_values(array_unique($indicators)));
        }

        $issueDateTime = $this->createDateTime(
            $despatch->issue_date->format('Y-m-d'),
            $despatch->issue_time
        );

        $greenterDespatch = (new GreenterDespatch)
            ->setVersion('2022')
            ->setTipoDoc($despatch->type_code) // 09: Guía Remitente, 31: Guía Transportista
            ->setSerie($despatch->series)
            ->setCorrelativo((string) $despatch->correlative)
            ->setFechaEmision($issueDateTime)
            ->setCompany($greenterCompany)
            ->setDestinatario($greenterClient)
            ->setEnvio($envio);

        if ($despatch->observations) {
            $greenterDespatch->setObservacion($this->sanitizeXmlText($despatch->observations));
        }

        // Proveedor / Tercero (SellerSupplierParty - obligatorio/frecuente en motivo 02 Compra)
        $supplier = is_array($greExtra['supplier'] ?? null) ? $greExtra['supplier'] : null;
        if (! $supplier && $codTraslado === '02' && ! empty($despatch->related_documents)) {
            foreach ($despatch->related_documents as $rel) {
                if (! empty($rel['supplier_ruc']) && ! empty($rel['supplier_name'])) {
                    $supplier = [
                        'doc_type' => '6',
                        'doc_number' => (string) $rel['supplier_ruc'],
                        'name' => (string) $rel['supplier_name'],
                    ];
                    break;
                }
            }
        }
        if ($supplier && ! empty($supplier['doc_number']) && ! empty($supplier['name'])) {
            $greenterDespatch->setTercero(
                (new GreenterClient)
                    ->setTipoDoc((string) ($supplier['doc_type'] ?? '6'))
                    ->setNumDoc((string) $supplier['doc_number'])
                    ->setRznSocial($this->sanitizeXmlText((string) $supplier['name']))
            );
        }

        // Documentos Relacionados (Factura, Boleta, etc.) — Catálogo 61 SUNAT GRE 2022
        if (! empty($despatch->related_documents)) {
            $catalog61 = [
                '01' => 'Factura',
                '03' => 'Boleta de Venta',
                '04' => 'Liquidación de Compra',
                '09' => 'Guía de Remisión Remitente',
                '12' => 'Ticket o cinta emitido por máquina registradora',
                '31' => 'Guía de Remisión Transportista',
                '48' => 'Comprobante de Operaciones - Ley N° 29972',
                '49' => 'Constancia de Depósito - IVAP (Ley 28211)',
                '50' => 'Declaración Aduanera de Mercancías',
                '52' => 'Declaración Simplificada (DS)',
                '65' => 'Autorización de Circulación para transportar MATPEL - Callao',
                '66' => 'Autorización de Circulación para transporte de carga y mercancías en Lima Metropolitana',
                '67' => 'Permiso de Operación Especial para el servicio de transporte de MATPEL - MTC',
                '68' => 'Habilitación Sanitaria de Transporte Terrestre de Productos Pesqueros y Acuícolas',
                '69' => 'Permiso / Autorización de operación de transporte de mercancías',
                '71' => 'Resolución de Adjudicación de bienes - SUNAT',
                '72' => 'Resolución de Comiso de bienes - SUNAT',
                '73' => 'Guía de Transporte Forestal o de Fauna - SERFOR',
                '74' => 'Guía de Tránsito - SUCAMEC',
                '75' => 'Autorización para operar como empresa de Saneamiento Ambiental - MINSA',
                '76' => 'Autorización para manejo y recojo de residuos sólidos peligrosos y no peligrosos',
                '77' => 'Certificado fitosanitario la movilización de plantas, productos vegetales, y otros artículos reglamentados',
                '78' => 'Registro Único de Usuarios y Transportistas de Alcohol Etílico',
                '80' => 'Constancia de Depósito - Detracción',
                '81' => 'Código de autorización emitida por el SCOP',
                '82' => 'Declaración jurada de cierre de embarque',
            ];
            $addDocs = [];
            foreach ($despatch->related_documents as $rel) {
                $docNum = ! empty($rel['number'])
                    ? (string) $rel['number']
                    : (! empty($rel['document_number'])
                        ? (string) $rel['document_number']
                        : trim(($rel['series'] ?? '').'-'.($rel['correlative'] ?? ''), '-'));
                $emisorRuc = $rel['supplier_ruc'] ?? $rel['company_number'] ?? $company->ruc;
                $docType = (string) ($rel['type_code'] ?? $rel['document_type'] ?? '01');
                $docTypeDesc = $rel['type_desc'] ?? ($catalog61[$docType] ?? 'Factura');
                $addDocs[] = (new AdditionalDoc)
                    ->setTipo($docType)
                    ->setTipoDesc($docTypeDesc)
                    ->setNro($docNum)
                    ->setEmisor($emisorRuc);
            }
            $greenterDespatch->setAddDocs($addDocs);
        }

        // Detalle de Items
        $details = [];
        foreach ($despatch->items as $index => $item) {
            $detail = (new DespatchDetail)
                ->setCodigo($item->internal_code ?: 'ITEM-'.($index + 1))
                ->setDescripcion($item->description)
                ->setUnidad($item->unit_code ?: 'NIU')
                ->setCantidad((float) $item->quantity);
            $details[] = $detail;
        }
        $greenterDespatch->setDetails($details);

        return $greenterDespatch;
    }

    private function sanitizeXmlText(?string $text): string
    {
        if ($text === null) {
            return '';
        }

        // Twig ya escapa caracteres XML o usa CDATA; solo limpiar caracteres de control y cierre CDATA
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;

        return trim(str_replace(']]>', ']] >', $clean));
    }

    private function createDateTime(string $date, string $time): DateTime
    {
        $timezone = new DateTimeZone('America/Lima');
        $cleanTime = trim($time);
        if (strlen($cleanTime) === 5) {
            $cleanTime .= ':00';
        }

        return new DateTime("{$date} {$cleanTime}", $timezone);
    }
}
