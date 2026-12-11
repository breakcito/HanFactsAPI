<?php

namespace App\Services\Greenter;

use App\Models\Despatch;
use DateTime;
use DateTimeZone;
use DOMDocument;
use DOMElement;

class GreenterTransportistDespatchBuilder
{
    private const NS_DESPATCH = 'urn:oasis:names:specification:ubl:schema:xsd:DespatchAdvice-2';

    private const NS_CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

    private const NS_CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    private const NS_DS = 'http://www.w3.org/2000/09/xmldsig#';

    private const NS_EXT = 'urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2';

    /**
     * Build unsigned UBL 2.1 XML for GRE Transportista (type_code = '31').
     */
    public function buildXml(Despatch $despatch): string
    {
        $despatch->loadMissing(['company', 'items']);
        $company = $despatch->company;
        $cData = $despatch->company_data ?? [];
        $greExtra = is_array($cData['gre_extra'] ?? null) ? $cData['gre_extra'] : [];

        $ruc = (string) ($cData['ruc'] ?? $company->ruc);
        $businessName = $this->sanitizeText((string) ($cData['business_name'] ?? $company->business_name));

        $issueDt = $this->createDateTime($despatch->issue_date->format('Y-m-d'), (string) $despatch->issue_time);
        $tzLima = new DateTimeZone('America/Lima');
        $transferDate = new DateTime($despatch->transfer_date->format('Y-m-d'), $tzLima);

        $dom = new DOMDocument('1.0', 'utf-8');
        $dom->formatOutput = false;

        $root = $dom->createElement('DespatchAdvice');
        $root->setAttribute('xmlns', self::NS_DESPATCH);
        $root->setAttribute('xmlns:ds', self::NS_DS);
        $root->setAttribute('xmlns:cac', self::NS_CAC);
        $root->setAttribute('xmlns:cbc', self::NS_CBC);
        $root->setAttribute('xmlns:ext', self::NS_EXT);
        $dom->appendChild($root);

        // ext:UBLExtensions (empty ExtensionContent for Greenter SignedXml)
        $ublExtensions = $dom->createElement('ext:UBLExtensions');
        $ublExtension = $dom->createElement('ext:UBLExtension');
        $extContent = $dom->createElement('ext:ExtensionContent');
        $ublExtension->appendChild($extContent);
        $ublExtensions->appendChild($ublExtension);
        $root->appendChild($ublExtensions);

        $this->appendCbc($dom, $root, 'UBLVersionID', '2.1');
        $this->appendCbc($dom, $root, 'CustomizationID', '2.0');
        $this->appendCbc($dom, $root, 'ID', $despatch->series.'-'.$despatch->correlative);
        $this->appendCbc($dom, $root, 'IssueDate', $issueDt->format('Y-m-d'));
        $this->appendCbc($dom, $root, 'IssueTime', $issueDt->format('H:i:s'));

        $typeCodeEl = $this->appendCbc($dom, $root, 'DespatchAdviceTypeCode', '31');
        $typeCodeEl->setAttribute('listAgencyName', 'PE:SUNAT');
        $typeCodeEl->setAttribute('listName', 'Tipo de Documento');
        $typeCodeEl->setAttribute('listURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo01');

        if (! empty($despatch->observations)) {
            $noteEl = $dom->createElement('cbc:Note');
            $noteEl->appendChild($dom->createCDATASection($this->sanitizeText($despatch->observations)));
            $root->appendChild($noteEl);
        }

        // AdditionalDocumentReference (Catalog 61)
        if (! empty($despatch->related_documents) && is_array($despatch->related_documents)) {
            $catalog61 = $this->catalog61();
            foreach ($despatch->related_documents as $rel) {
                $docNum = ! empty($rel['number'])
                    ? (string) $rel['number']
                    : (! empty($rel['document_number'])
                        ? (string) $rel['document_number']
                        : trim((string) ($rel['series'] ?? '').'-'.(string) ($rel['correlative'] ?? '')));
                $emisorRuc = ! empty($rel['supplier_ruc'])
                    ? (string) $rel['supplier_ruc']
                    : (! empty($rel['company_number']) ? (string) $rel['company_number'] : $ruc);
                $docType = ! empty($rel['type_code'])
                    ? (string) $rel['type_code']
                    : (! empty($rel['document_type']) ? (string) $rel['document_type'] : '01');
                $docTypeDesc = ! empty($rel['type_desc'])
                    ? (string) $rel['type_desc']
                    : ($catalog61[$docType] ?? 'Factura');

                $addRef = $dom->createElement('cac:AdditionalDocumentReference');
                $this->appendCbc($dom, $addRef, 'ID', $docNum);

                $docTypeCodeEl = $this->appendCbc($dom, $addRef, 'DocumentTypeCode', $docType);
                $docTypeCodeEl->setAttribute('listAgencyName', 'PE:SUNAT');
                $docTypeCodeEl->setAttribute('listName', 'Documento relacionado al transporte');
                $docTypeCodeEl->setAttribute('listURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo61');

                $this->appendCbc($dom, $addRef, 'DocumentType', $docTypeDesc);

                if ($emisorRuc !== '') {
                    $issuerParty = $dom->createElement('cac:IssuerParty');
                    $partyId = $dom->createElement('cac:PartyIdentification');
                    $idEl = $this->appendCbc($dom, $partyId, 'ID', $emisorRuc);
                    $idEl->setAttribute('schemeID', '6');
                    $idEl->setAttribute('schemeName', 'Documento de Identidad');
                    $idEl->setAttribute('schemeAgencyName', 'PE:SUNAT');
                    $idEl->setAttribute('schemeURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo06');
                    $issuerParty->appendChild($partyId);
                    $addRef->appendChild($issuerParty);
                }

                $root->appendChild($addRef);
            }
        }

        // cac:Signature
        $signature = $dom->createElement('cac:Signature');
        $this->appendCbc($dom, $signature, 'ID', 'SIGN'.$ruc);
        $signatoryParty = $dom->createElement('cac:SignatoryParty');
        $sigPartyId = $dom->createElement('cac:PartyIdentification');
        $this->appendCbc($dom, $sigPartyId, 'ID', $ruc);
        $signatoryParty->appendChild($sigPartyId);
        $sigPartyName = $dom->createElement('cac:PartyName');
        $sigNameEl = $dom->createElement('cbc:Name');
        $sigNameEl->appendChild($dom->createCDATASection($businessName));
        $sigPartyName->appendChild($sigNameEl);
        $signatoryParty->appendChild($sigPartyName);
        $signature->appendChild($signatoryParty);
        $digSigAttach = $dom->createElement('cac:DigitalSignatureAttachment');
        $extRef = $dom->createElement('cac:ExternalReference');
        $this->appendCbc($dom, $extRef, 'URI', '#GREENTER-SIGN');
        $digSigAttach->appendChild($extRef);
        $signature->appendChild($digSigAttach);
        $root->appendChild($signature);

        // cac:DespatchSupplierParty (Issuer Transportista)
        $supplierParty = $dom->createElement('cac:DespatchSupplierParty');
        $supplierParty->appendChild($this->buildPartyElement($dom, '6', $ruc, $businessName));
        $root->appendChild($supplierParty);

        // cac:DeliveryCustomerParty (Destinatario / Recipient)
        $deliveryCustomerParty = $dom->createElement('cac:DeliveryCustomerParty');
        $deliveryCustomerParty->appendChild($this->buildPartyElement(
            $dom,
            (string) $despatch->recipient_doc_type,
            (string) $despatch->recipient_doc_number,
            $this->sanitizeText((string) $despatch->recipient_name)
        ));
        $root->appendChild($deliveryCustomerParty);

        // Optional cac:SellerSupplierParty (Subcontratador if provided)
        $subcontractor = is_array($greExtra['subcontractor'] ?? null) ? $greExtra['subcontractor'] : null;
        if ($subcontractor && ! empty($subcontractor['doc_number'])) {
            $sellerParty = $dom->createElement('cac:SellerSupplierParty');
            $sellerParty->appendChild($this->buildPartyElement(
                $dom,
                (string) ($subcontractor['doc_type'] ?? '6'),
                (string) $subcontractor['doc_number'],
                $this->sanitizeText((string) ($subcontractor['name'] ?? '-'))
            ));
            $root->appendChild($sellerParty);
        }

        // cac:Shipment (NO HandlingCode, NO TransportModeCode for GRE 31)
        $shipment = $dom->createElement('cac:Shipment');
        $this->appendCbc($dom, $shipment, 'ID', 'SUNAT_Envio');

        $grossWeight = $this->appendCbc(
            $dom,
            $shipment,
            'GrossWeightMeasure',
            number_format((float) $despatch->total_weight, 3, '.', '')
        );
        $grossWeight->setAttribute('unitCode', (string) ($despatch->weight_unit ?: 'KGM'));

        if ($despatch->packages_count && (int) $despatch->packages_count > 0) {
            $this->appendCbc($dom, $shipment, 'TotalTransportHandlingUnitQuantity', (string) (int) $despatch->packages_count);
        }

        // SpecialInstructions (valid GRE-31 indicators + freight_payer)
        $allowedGre31Indicators = [
            'SUNAT_Envio_IndicadorTransbordoProgramado',
            'SUNAT_Envio_IndicadorRetornoVehiculoEnvaseVacio',
            'SUNAT_Envio_IndicadorRetornoVehiculoVacio',
            'SUNAT_Envio_IndicadorTransporteSubcontratado',
            'SUNAT_Envio_IndicadorTrasladoTotal',
            'SUNAT_Envio_IndicadorPagadorFlete_Remitente',
            'SUNAT_Envio_IndicadorPagadorFlete_Subcontratador',
            'SUNAT_Envio_IndicadorPagadorFlete_Tercero',
        ];
        $specialInstructions = [];
        if (! empty($greExtra['indicators']) && is_array($greExtra['indicators'])) {
            foreach ($greExtra['indicators'] as $ind) {
                $cleanInd = trim((string) $ind);
                if ($cleanInd !== '' && in_array($cleanInd, $allowedGre31Indicators, true)) {
                    $specialInstructions[] = $cleanInd;
                }
            }
        }
        $freightPayer = strtolower(trim((string) ($greExtra['freight_payer'] ?? '')));
        $freightIndicator = match ($freightPayer) {
            'remitente' => 'SUNAT_Envio_IndicadorPagadorFlete_Remitente',
            'subcontratador' => 'SUNAT_Envio_IndicadorPagadorFlete_Subcontratador',
            'tercero' => 'SUNAT_Envio_IndicadorPagadorFlete_Tercero',
            default => null,
        };
        if ($freightIndicator !== null && ! in_array($freightIndicator, $specialInstructions, true)) {
            $specialInstructions[] = $freightIndicator;
        }
        foreach (array_values(array_unique($specialInstructions)) as $instruction) {
            $this->appendCbc($dom, $shipment, 'SpecialInstructions', $instruction);
        }

        // cac:ShipmentStage (NO TransportModeCode)
        $stage = $dom->createElement('cac:ShipmentStage');
        $transitPeriod = $dom->createElement('cac:TransitPeriod');
        $this->appendCbc($dom, $transitPeriod, 'StartDate', $transferDate->format('Y-m-d'));
        $stage->appendChild($transitPeriod);

        // cac:CarrierParty (Issuer transportista + MTC registration)
        $carrierParty = $dom->createElement('cac:CarrierParty');
        $carrierPartyId = $dom->createElement('cac:PartyIdentification');
        $carrierIdEl = $this->appendCbc($dom, $carrierPartyId, 'ID', $ruc);
        $carrierIdEl->setAttribute('schemeID', '6');
        $carrierIdEl->setAttribute('schemeName', 'Documento de Identidad');
        $carrierIdEl->setAttribute('schemeAgencyName', 'PE:SUNAT');
        $carrierIdEl->setAttribute('schemeURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo06');
        $carrierParty->appendChild($carrierPartyId);

        $carrierLegal = $dom->createElement('cac:PartyLegalEntity');
        $carrierRegName = $dom->createElement('cbc:RegistrationName');
        $carrierRegName->appendChild($dom->createCDATASection($businessName));
        $carrierLegal->appendChild($carrierRegName);

        $rawMtc = (string) ($greExtra['mtc'] ?? $despatch->carrier_mtc ?? '');
        $cleanMtc = trim((string) preg_replace('/[^A-Z0-9\-]/', '', strtoupper($rawMtc)));
        if ($cleanMtc !== '') {
            $this->appendCbc($dom, $carrierLegal, 'CompanyID', $cleanMtc);
        }
        $carrierParty->appendChild($carrierLegal);
        $stage->appendChild($carrierParty);

        // cac:DriverPerson
        if (! empty($despatch->driver_doc_number)) {
            $fullDriverName = trim((string) ($despatch->driver_name ?: 'CONDUCTOR'));
            $parts = preg_split('/\s+/', $fullDriverName, 2);
            $firstName = $parts[0] ?? 'CONDUCTOR';
            $lastName = $parts[1] ?? $firstName;

            $driverPerson = $dom->createElement('cac:DriverPerson');
            $driverIdEl = $this->appendCbc($dom, $driverPerson, 'ID', (string) $despatch->driver_doc_number);
            $driverIdEl->setAttribute('schemeID', (string) ($despatch->driver_doc_type ?: '1'));
            $driverIdEl->setAttribute('schemeName', 'Documento de Identidad');
            $driverIdEl->setAttribute('schemeAgencyName', 'PE:SUNAT');
            $driverIdEl->setAttribute('schemeURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo06');

            $this->appendCbc($dom, $driverPerson, 'FirstName', $this->sanitizeText($firstName));
            $this->appendCbc($dom, $driverPerson, 'FamilyName', $this->sanitizeText($lastName));
            $this->appendCbc($dom, $driverPerson, 'JobTitle', 'Principal');

            $licenseRef = $dom->createElement('cac:IdentityDocumentReference');
            $this->appendCbc($dom, $licenseRef, 'ID', (string) ($despatch->driver_license ?: '-'));
            $driverPerson->appendChild($licenseRef);

            $stage->appendChild($driverPerson);
        }

        $shipment->appendChild($stage);

        // cac:Delivery (DeliveryAddress, DespatchAddress, DespatchParty for shipper)
        $shipper = is_array($greExtra['shipper'] ?? null) ? $greExtra['shipper'] : [];
        $shipperDocType = (string) ($shipper['doc_type'] ?? '6');
        $shipperDocNumber = (string) ($shipper['doc_number'] ?? $ruc);
        $shipperName = $this->sanitizeText((string) ($shipper['name'] ?? $businessName));

        $delivery = $dom->createElement('cac:Delivery');

        // DeliveryAddress (Punto de llegada)
        $deliveryAddr = $dom->createElement('cac:DeliveryAddress');
        $destUbigeo = $this->appendCbc($dom, $deliveryAddr, 'ID', (string) $despatch->destination_ubigeo);
        $destUbigeo->setAttribute('schemeAgencyName', 'PE:INEI');
        $destUbigeo->setAttribute('schemeName', 'Ubigeos');
        if (! empty($greExtra['destination_cod_local'])) {
            $addrType = $this->appendCbc($dom, $deliveryAddr, 'AddressTypeCode', (string) $greExtra['destination_cod_local']);
            $addrType->setAttribute('listID', (string) ($greExtra['destination_ruc'] ?? $despatch->recipient_doc_number));
        }
        $destAddrLine = $dom->createElement('cac:AddressLine');
        $destLineCbc = $dom->createElement('cbc:Line');
        $destLineCbc->appendChild($dom->createCDATASection($this->sanitizeText((string) $despatch->destination_address)));
        $destAddrLine->appendChild($destLineCbc);
        $deliveryAddr->appendChild($destAddrLine);
        $delivery->appendChild($deliveryAddr);

        // cac:Despatch (DespatchAddress + DespatchParty)
        $despatchNode = $dom->createElement('cac:Despatch');
        $despatchAddr = $dom->createElement('cac:DespatchAddress');
        $origUbigeo = $this->appendCbc($dom, $despatchAddr, 'ID', (string) $despatch->origin_ubigeo);
        $origUbigeo->setAttribute('schemeAgencyName', 'PE:INEI');
        $origUbigeo->setAttribute('schemeName', 'Ubigeos');
        if (! empty($greExtra['origin_cod_local'])) {
            $addrType = $this->appendCbc($dom, $despatchAddr, 'AddressTypeCode', (string) $greExtra['origin_cod_local']);
            $addrType->setAttribute('listID', (string) ($greExtra['origin_ruc'] ?? $shipperDocNumber));
        }
        $origAddrLine = $dom->createElement('cac:AddressLine');
        $origLineCbc = $dom->createElement('cbc:Line');
        $origLineCbc->appendChild($dom->createCDATASection($this->sanitizeText((string) $despatch->origin_address)));
        $origAddrLine->appendChild($origLineCbc);
        $despatchAddr->appendChild($origAddrLine);
        $despatchNode->appendChild($despatchAddr);

        // cac:DespatchParty (Remitente / Shipper)
        $despatchParty = $dom->createElement('cac:DespatchParty');
        $shipperPartyId = $dom->createElement('cac:PartyIdentification');
        $shipperIdEl = $this->appendCbc($dom, $shipperPartyId, 'ID', $shipperDocNumber);
        $shipperIdEl->setAttribute('schemeID', $shipperDocType);
        $shipperIdEl->setAttribute('schemeName', 'Documento de Identidad');
        $shipperIdEl->setAttribute('schemeAgencyName', 'PE:SUNAT');
        $shipperIdEl->setAttribute('schemeURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo06');
        $despatchParty->appendChild($shipperPartyId);

        $shipperLegal = $dom->createElement('cac:PartyLegalEntity');
        $shipperRegName = $dom->createElement('cbc:RegistrationName');
        $shipperRegName->appendChild($dom->createCDATASection($shipperName));
        $shipperLegal->appendChild($shipperRegName);
        $despatchParty->appendChild($shipperLegal);
        $despatchNode->appendChild($despatchParty);

        $delivery->appendChild($despatchNode);
        $shipment->appendChild($delivery);

        // cac:TransportHandlingUnit -> cac:TransportEquipment (plate & TUCE)
        if (! empty($despatch->vehicle_plate)) {
            $handlingUnit = $dom->createElement('cac:TransportHandlingUnit');
            $equipment = $dom->createElement('cac:TransportEquipment');

            $cleanPlate = (string) (preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $despatch->vehicle_plate)) ?: $despatch->vehicle_plate);
            $this->appendCbc($dom, $equipment, 'ID', $cleanPlate);

            if (! empty($despatch->vehicle_certificate)) {
                $cleanTuce = trim((string) preg_replace('/[^A-Z0-9\-]/', '', strtoupper((string) $despatch->vehicle_certificate)));
                if ($cleanTuce !== '') {
                    $means = $dom->createElement('cac:ApplicableTransportMeans');
                    $this->appendCbc($dom, $means, 'RegistrationNationalityID', $cleanTuce);
                    $equipment->appendChild($means);
                }
            }

            if (! empty($despatch->secondary_vehicle_plate)) {
                $cleanSecPlate = (string) (preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $despatch->secondary_vehicle_plate)) ?: $despatch->secondary_vehicle_plate);
                $attached = $dom->createElement('cac:AttachedTransportEquipment');
                $this->appendCbc($dom, $attached, 'ID', $cleanSecPlate);
                $equipment->appendChild($attached);
            }

            $handlingUnit->appendChild($equipment);
            $shipment->appendChild($handlingUnit);
        }

        $root->appendChild($shipment);

        // cac:DespatchLine items
        foreach ($despatch->items as $index => $item) {
            $lineIndex = (string) ($index + 1);
            $line = $dom->createElement('cac:DespatchLine');
            $this->appendCbc($dom, $line, 'ID', $lineIndex);

            $qtyFormatted = rtrim(rtrim(number_format((float) $item->quantity, 10, '.', ''), '0'), '.');
            if ($qtyFormatted === '') {
                $qtyFormatted = '0';
            }
            $qtyEl = $this->appendCbc($dom, $line, 'DeliveredQuantity', $qtyFormatted);
            $qtyEl->setAttribute('unitCode', (string) ($item->unit_code ?: 'NIU'));

            $orderRef = $dom->createElement('cac:OrderLineReference');
            $this->appendCbc($dom, $orderRef, 'LineID', $lineIndex);
            $line->appendChild($orderRef);

            $itemEl = $dom->createElement('cac:Item');
            $descEl = $dom->createElement('cbc:Description');
            $descEl->appendChild($dom->createCDATASection($this->sanitizeText((string) $item->description)));
            $itemEl->appendChild($descEl);

            $sellersId = $dom->createElement('cac:SellersItemIdentification');
            $this->appendCbc($dom, $sellersId, 'ID', (string) ($item->internal_code ?: 'ITEM-'.$lineIndex));
            $itemEl->appendChild($sellersId);

            $line->appendChild($itemEl);
            $root->appendChild($line);
        }

        return (string) $dom->saveXML();
    }

    private function buildPartyElement(DOMDocument $dom, string $schemeId, string $docNumber, string $name): DOMElement
    {
        $party = $dom->createElement('cac:Party');

        $partyId = $dom->createElement('cac:PartyIdentification');
        $idEl = $this->appendCbc($dom, $partyId, 'ID', $docNumber);
        $idEl->setAttribute('schemeID', $schemeId);
        $idEl->setAttribute('schemeName', 'Documento de Identidad');
        $idEl->setAttribute('schemeAgencyName', 'PE:SUNAT');
        $idEl->setAttribute('schemeURI', 'urn:pe:gob:sunat:cpe:see:gem:catalogos:catalogo06');
        $party->appendChild($partyId);

        $legal = $dom->createElement('cac:PartyLegalEntity');
        $regName = $dom->createElement('cbc:RegistrationName');
        $regName->appendChild($dom->createCDATASection($name));
        $legal->appendChild($regName);
        $party->appendChild($legal);

        return $party;
    }

    private function appendCbc(DOMDocument $dom, DOMElement $parent, string $name, string $value): DOMElement
    {
        $el = $dom->createElement('cbc:'.$name);
        $el->appendChild($dom->createTextNode($value));
        $parent->appendChild($el);

        return $el;
    }

    private function sanitizeText(?string $text): string
    {
        if ($text === null) {
            return '';
        }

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

    /**
     * @return array<int|string, string>
     */
    private function catalog61(): array
    {
        return [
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
    }
}
