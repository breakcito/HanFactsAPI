<?php

namespace App\Services\Greenter;

use App\Models\Document;
use App\Services\Support\NumeroALetras;
use DateTime;
use DateTimeZone;
use Greenter\Model\Client\Client as GreenterClient;
use Greenter\Model\Company\Address as GreenterAddress;
use Greenter\Model\Company\Company as GreenterCompany;
use Greenter\Model\Sale\Charge;
use Greenter\Model\Sale\Cuota;
use Greenter\Model\Sale\DetailAttribute;
use Greenter\Model\Sale\Detraction;
use Greenter\Model\Sale\Document as GreenterDocRel;
use Greenter\Model\Sale\FormaPagos\FormaPagoContado;
use Greenter\Model\Sale\FormaPagos\FormaPagoCredito;
use Greenter\Model\Sale\Invoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\Prepayment;
use Greenter\Model\Sale\SaleDetail;

class GreenterInvoiceBuilder
{
    public function build(Document $document): Invoice
    {
        $document->loadMissing(['company', 'appliedAdvances']);
        $company = $document->company;
        $cData = $document->company_data ?? [];
        $establishmentCode = $document->establishment_code ?: ($company->establishment_code ?: '0000');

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
                    ->setDireccion($cData['address'] ?? $company->address ?: 'AV. PRINCIPAL 123')
                    ->setCodLocal($establishmentCode)
            );

        $extraFields = is_array($document->extra_fields) ? $document->extra_fields : [];
        $clientUbigeo = $document->getAttribute('client_ubigeo') ?? $extraFields['client_ubigeo'] ?? null;
        $clientDepartment = $document->getAttribute('client_department') ?? $extraFields['client_department'] ?? null;
        $clientProvince = $document->getAttribute('client_province') ?? $extraFields['client_province'] ?? null;
        $clientDistrict = $document->getAttribute('client_district') ?? $extraFields['client_district'] ?? null;

        $clientAddress = (new GreenterAddress)
            ->setDireccion($document->client_address ?: '-');
        if (! empty($clientUbigeo)) {
            $clientAddress->setUbigueo((string) $clientUbigeo);
        }
        if (! empty($clientDepartment)) {
            $clientAddress->setDepartamento((string) $clientDepartment);
        }
        if (! empty($clientProvince)) {
            $clientAddress->setProvincia((string) $clientProvince);
        }
        if (! empty($clientDistrict)) {
            $clientAddress->setDistrito((string) $clientDistrict);
        }

        $greenterClient = (new GreenterClient)
            ->setTipoDoc($document->client_doc_type)
            ->setNumDoc($document->client_doc_number)
            ->setRznSocial($document->client_name)
            ->setAddress($clientAddress);
        if (! empty($document->client_email)) {
            $greenterClient->setEmail($document->client_email);
        }

        $issueDateTime = $this->createDateTime(
            $document->issue_date->format('Y-m-d'),
            $document->issue_time
        );

        $taxable = (float) $document->total_taxable;
        $unaffected = (float) $document->total_unaffected;
        $exonerated = (float) $document->total_exonerated;
        $exportation = (float) ($document->total_exportation ?? 0.00);
        $free = (float) ($document->total_free ?? 0.00);
        $igv = (float) $document->total_igv;
        $icbper = (float) $document->total_icbper;
        $total = (float) $document->total;

        // Pre-calcular suma de anticipos aplicados para UBL 2.1 (LineExtensionAmount, AllowanceCharge 04/05/06, TaxInclusiveAmount)
        $anticipos = [];
        $totalAnticipos = 0.0;
        $anticiposByCode = ['04' => 0.0, '05' => 0.0, '06' => 0.0];

        if (! empty($document->prepayments)) {
            foreach ($document->prepayments as $ant) {
                $antTotal = (float) $ant['total'];
                $codTipo = $this->resolvePrepaymentCodTipo(
                    $ant['cod_tipo'] ?? null,
                    $ant['igv_type'] ?? null,
                    $igv,
                    $taxable,
                    $exonerated,
                    $unaffected,
                    $document
                );
                $anticipos[] = (new Prepayment)
                    ->setTipoDocRel($ant['type_code'] ?? '02')
                    ->setNroDocRel($ant['number'])
                    ->setTotal($antTotal);
                $totalAnticipos += $antTotal;
                $anticiposByCode[$codTipo] = ($anticiposByCode[$codTipo] ?? 0.0) + $antTotal;
            }
        } elseif ($document->appliedAdvances && $document->appliedAdvances->isNotEmpty()) {
            $document->loadMissing('appliedAdvances.advanceDocument');
            foreach ($document->appliedAdvances as $adv) {
                $antTotal = (float) $adv->amount;
                $docRelType = ($adv->advance_type_code === '03') ? '03' : '02';
                $advDoc = $adv->advanceDocument;
                $codTipo = $advDoc
                    ? $this->resolvePrepaymentCodTipo(
                        null,
                        null,
                        (float) $advDoc->total_igv,
                        (float) $advDoc->total_taxable,
                        (float) $advDoc->total_exonerated,
                        (float) $advDoc->total_unaffected,
                        $advDoc
                    )
                    : $this->resolvePrepaymentCodTipo(null, null, $igv, $taxable, $exonerated, $unaffected, $document);

                $anticipos[] = (new Prepayment)
                    ->setTipoDocRel($docRelType)
                    ->setNroDocRel("{$adv->advance_series}-{$adv->advance_correlative}")
                    ->setTotal($antTotal);
                $totalAnticipos += $antTotal;
                $anticiposByCode[$codTipo] = ($anticiposByCode[$codTipo] ?? 0.0) + $antTotal;
            }
        }

        $totalAnticiposBase = ($anticiposByCode['04'] / 1.18) + $anticiposByCode['05'] + $anticiposByCode['06'];

        // En UBL 2.1 con anticipos: valorVenta (LineExtensionAmount) es la suma bruta de líneas (antes de deducir anticipos),
        // subTotal (TaxInclusiveAmount) es el total bruto antes de PrepaidAmount, y mtoImpVenta (PayableAmount) es el neto a pagar.
        $grossLineValorVenta = 0.0;
        foreach ($document->items as $it) {
            $itIgvType = $it->igv_type ?: '10';
            if (! in_array($itIgvType, ['11', '12', '13', '14', '15', '16', '21', '31', '32', '33', '34', '35', '36', '37'], true)) {
                $grossLineValorVenta += (float) $it->quantity * (float) $it->unit_value;
            }
        }
        $valorVentaUbl = $totalAnticipos > 0
            ? ($grossLineValorVenta > 0 ? $grossLineValorVenta : ($taxable + $unaffected + $exonerated + $exportation + $totalAnticiposBase))
            : ($taxable + $unaffected + $exonerated + $exportation);
        $subTotalUbl = $totalAnticipos > 0 ? ($total + $totalAnticipos) : $total;

        $hasOtherOps = ($unaffected > 0 || $exonerated > 0 || $exportation > 0 || $free > 0);

        $invoice = (new Invoice)
            ->setUblVersion('2.1')
            ->setTipoOperacion($document->operation_type ?: '0101')
            ->setTipoDoc($document->type_code) // 01: Factura, 03: Boleta
            ->setSerie($document->series)
            ->setCorrelativo((string) $document->correlative)
            ->setFechaEmision($issueDateTime)
            ->setTipoMoneda($document->currency)
            ->setCompany($greenterCompany)
            ->setClient($greenterClient)
            ->setMtoOperGravadas(($taxable > 0 || ! $hasOtherOps) ? $taxable : null)
            ->setMtoOperInafectas($unaffected > 0 ? $unaffected : null)
            ->setMtoOperExoneradas($exonerated > 0 ? $exonerated : null)
            ->setMtoOperExportacion($exportation > 0 ? $exportation : null)
            ->setMtoOperGratuitas($free > 0 ? $free : null)
            ->setMtoIGV($igv)
            ->setTotalImpuestos($igv + $icbper)
            ->setValorVenta($valorVentaUbl)
            ->setSubTotal($subTotalUbl)
            ->setMtoImpVenta($total);

        if (! empty($document->observations)) {
            $invoice->setObservacion($document->observations);
        }

        // ICBPER at document level
        if ($icbper > 0) {
            $invoice->setIcbper($icbper);
        }

        // Purchase order (Orden de Compra)
        if ($document->purchase_order) {
            $invoice->setCompra($document->purchase_order);
        }

        // Fecha de vencimiento si aplica (en crédito se conserva aunque coincida con la fecha de emisión)
        $isCredit = strtolower((string) $document->payment_method) === 'credito';
        if ($document->due_date && ($isCredit || $document->due_date->gt($document->issue_date))) {
            $invoice->setFecVencimiento(new DateTime($document->due_date->format('Y-m-d'), new DateTimeZone('America/Lima')));
        }

        // Forma de pago
        if ($isCredit) {
            $creditAmount = $total;
            if (! empty($document->installments)) {
                $installmentsSum = 0.0;
                $cuotas = [];
                foreach ($document->installments as $inst) {
                    $instAmount = (float) $inst['amount'];
                    $installmentsSum += $instAmount;
                    $cuotas[] = (new Cuota)
                        ->setMonto($instAmount)
                        ->setFechaPago(new DateTime($inst['due_date'], new DateTimeZone('America/Lima')));
                }
                if ($installmentsSum > 0) {
                    $creditAmount = round($installmentsSum, 2);
                }
                $invoice->setFormaPago(new FormaPagoCredito($creditAmount));
                $invoice->setCuotas($cuotas);
            } else {
                if (! empty($document->detraction) && ! empty($document->detraction['percent'])) {
                    $detrPercent = (float) $document->detraction['percent'];
                    $creditAmount = round($total * (1 - ($detrPercent / 100)), 2);
                }
                $invoice->setFormaPago(new FormaPagoCredito($creditAmount));
            }
        } else {
            $invoice->setFormaPago(new FormaPagoContado);
        }

        // Retenciones y Descuentos globales (incluyendo AllowanceCharge 04/05/06 obligatorio por anticipos)
        $descuentos = [];
        foreach ($anticiposByCode as $codTipo => $groupTotal) {
            if ($groupTotal <= 0) {
                continue;
            }
            $anticipoBase = ($codTipo === '04') ? ($groupTotal / 1.18) : $groupTotal;
            $descuentos[] = (new Charge)
                ->setCodTipo($codTipo)
                ->setFactor(1.0)
                ->setMontoBase($anticipoBase)
                ->setMonto($anticipoBase);
        }
        if (! empty($document->retention)) {
            $ret = $document->retention;
            $descuentos[] = (new Charge)
                ->setCodTipo((string) ($ret['code'] ?? '62'))
                ->setMontoBase((float) ($ret['base_amount'] ?? $total))
                ->setFactor((float) ($ret['percent'] ?? 0.03))
                ->setMonto((float) ($ret['amount'] ?? 0.00));
        }

        $discount = (float) $document->total_discount;
        if ($discount > 0) {
            $baseBeforeDiscount = $taxable > 0
                ? ($taxable + $discount)
                : ($unaffected + $exonerated + $exportation + $discount);
            $factor = $baseBeforeDiscount > 0 ? round($discount / $baseBeforeDiscount, 5) : 0.0;
            $descuentos[] = (new Charge)
                ->setCodTipo('02')
                ->setFactor($factor)
                ->setMontoBase($baseBeforeDiscount)
                ->setMonto($discount);
        }

        if (! empty($descuentos)) {
            $invoice->setDescuentos($descuentos);
        }

        // Detracciones (en SUNAT UBL 2.1 el monto siempre se informa en PEN redondeado a enteros)
        if (! empty($document->detraction)) {
            $detr = $document->detraction;
            $detraccion = (new Detraction)
                ->setCodMedioPago($detr['payment_method_code'] ?? '003')
                ->setCtaBanco($detr['bank_account'])
                ->setCodBienDetraccion($detr['service_code'])
                ->setPercent((float) $detr['percent'])
                ->setMount((float) round((float) $detr['amount'], 0));
            $invoice->setDetraccion($detraccion);
        }

        // Anticipos (pre-calculados arriba)
        if (! empty($anticipos)) {
            $invoice->setAnticipos($anticipos)
                ->setTotalAnticipos($totalAnticipos);
        }

        // Guías y Documentos Relacionados
        if (! empty($document->related_documents)) {
            $guias = [];
            $relDocs = [];
            foreach ($document->related_documents as $rel) {
                $relType = (string) ($rel['type_code'] ?? '09');
                $docRel = (new GreenterDocRel)
                    ->setTipoDoc($relType)
                    ->setNroDoc($rel['number']);
                if (in_array($relType, ['09', '31'], true)) {
                    $guias[] = $docRel;
                } else {
                    $relDocs[] = $docRel;
                }
            }
            if (! empty($guias)) {
                $invoice->setGuias($guias);
            }
            if (! empty($relDocs)) {
                $invoice->setRelDocs($relDocs);
            }
        }

        // Items
        $details = [];
        $mtoIGVGratuitas = 0.00;
        $hasGratuitas = false;

        foreach ($document->items as $index => $item) {
            $qty = (float) $item->quantity;
            $unitVal = (float) $item->unit_value;
            $unitPrice = (float) $item->unit_price;
            $igvAmount = (float) $item->igv_amount;
            $igvType = $item->igv_type ?: '10';

            $isGratuita = in_array($igvType, ['11', '12', '13', '14', '15', '16', '21', '31', '32', '33', '34', '35', '36', '37']);
            $isGravadaGratuita = in_array($igvType, ['11', '12', '13', '14', '15', '16']);
            $isGravado = in_array($igvType, ['10', '17']);
            $isExport = ($igvType === '40');

            $detail = (new SaleDetail)
                ->setCodProducto($item->internal_code ?: 'ITEM-'.($index + 1))
                ->setUnidad($item->unit_code ?: 'NIU')
                ->setDescripcion($item->description)
                ->setCantidad($qty)
                ->setTipAfeIgv($igvType);

            $lineTotalImpuestos = 0.00;

            if ($isGratuita) {
                $hasGratuitas = true;
                $refVal = $unitVal > 0 ? $unitVal : $unitPrice;
                $baseIgv = $qty * $refVal;
                $detail->setMtoValorUnitario(0.00)
                    ->setMtoPrecioUnitario(0.00)
                    ->setMtoValorGratuito($refVal)
                    ->setMtoValorVenta(0.00);

                if ($isGravadaGratuita) {
                    $calcIgv = $igvAmount > 0 ? $igvAmount : round($baseIgv * 0.18, 2);
                    $detail->setPorcentajeIgv(18.00)
                        ->setMtoBaseIgv($baseIgv)
                        ->setIgv($calcIgv);
                    $lineTotalImpuestos = $calcIgv;
                    $mtoIGVGratuitas += $calcIgv;
                } else {
                    $detail->setPorcentajeIgv(0.00)
                        ->setMtoBaseIgv($baseIgv)
                        ->setIgv(0.00);
                }
            } elseif ($isExport) {
                $lineVal = $qty * $unitVal;
                $detail->setMtoValorUnitario($unitVal)
                    ->setMtoPrecioUnitario($unitPrice)
                    ->setPorcentajeIgv(0.00)
                    ->setMtoBaseIgv($lineVal)
                    ->setIgv(0.00)
                    ->setMtoValorVenta($lineVal);
            } else {
                $lineVal = $qty * $unitVal;
                $porcentajeIgv = $isGravado ? 18.00 : 0.00;

                $detail->setMtoValorUnitario($unitVal)
                    ->setMtoPrecioUnitario($unitPrice)
                    ->setPorcentajeIgv($porcentajeIgv)
                    ->setMtoBaseIgv($lineVal)
                    ->setIgv($igvAmount)
                    ->setMtoValorVenta($lineVal);
                $lineTotalImpuestos = $igvAmount;
            }

            if (! empty($item->attributes['icbper']) || ! empty($item->attributes['icbper_amount'])) {
                $factor = (float) ($item->attributes['factor_icbper'] ?? 0.50);
                $itemIcbper = (float) ($item->attributes['icbper_amount'] ?? ($qty * $factor));
                if ($itemIcbper > 0) {
                    $detail->setIcbper($itemIcbper)
                        ->setFactorIcbper($factor);
                    $lineTotalImpuestos += $itemIcbper;
                }
            }

            $detail->setTotalImpuestos($lineTotalImpuestos);

            $itemAttributes = [];
            if (! empty($item->attributes['code']) && ! empty($item->attributes['name'])) {
                $itemAttributes[] = (new DetailAttribute)
                    ->setCode((string) $item->attributes['code'])
                    ->setName((string) $item->attributes['name'])
                    ->setValue(isset($item->attributes['value']) ? (string) $item->attributes['value'] : null);
            }
            if (! empty($document->plate_number)) {
                $hasPlateAttr = false;
                foreach ($itemAttributes as $attr) {
                    if (in_array($attr->getCode(), ['7000', '5010'], true)) {
                        $hasPlateAttr = true;
                        break;
                    }
                }
                if (! $hasPlateAttr) {
                    $itemAttributes[] = (new DetailAttribute)
                        ->setCode('7000')
                        ->setName('Gastos Art. 37 Renta: Número de Placa')
                        ->setValue(trim((string) $document->plate_number));
                }
            }
            if (! empty($itemAttributes)) {
                $detail->setAtributos($itemAttributes);
            }

            $details[] = $detail;
        }
        $invoice->setDetails($details);

        if ($hasGratuitas && $mtoIGVGratuitas > 0) {
            $invoice->setMtoIGVGratuitas($mtoIGVGratuitas);
        }

        // Legends
        $legends = [
            (new Legend)
                ->setCode('1000') // Importe total en letras
                ->setValue(NumeroALetras::convert($document->total, $document->currency)),
        ];

        if ($hasGratuitas || $free > 0) {
            $legends[] = (new Legend)
                ->setCode('1002')
                ->setValue('TRANSFERENCIA GRATUITA DE UN BIEN Y/O SERVICIO PRESTADO GRATUITAMENTE');
        }

        if (! empty($document->detraction)) {
            $detrService = (string) ($document->detraction['service_code'] ?? '');
            $opType = (string) ($document->operation_type ?? '');
            $detrLegend = match (true) {
                $opType === '1004' || $detrService === '027' => 'Operación sujeta a detracción - Servicio de Transporte de Carga',
                $opType === '1002' || $detrService === '004' => 'Operación sujeta a detracción - Recursos Hidrobiológicos',
                $opType === '1003' || $detrService === '026' || $detrService === '028' => 'Operación sujeta a detracción - Servicio de Transporte de Personas',
                default => 'Operación sujeta a detracción',
            };
            $legends[] = (new Legend)
                ->setCode('2006')
                ->setValue($detrLegend);
        }

        $invoice->setLegends($legends);

        return $invoice;
    }

    private function resolvePrepaymentCodTipo(
        ?string $explicitCodTipo,
        ?string $igvType,
        float $igv,
        float $taxable,
        float $exonerated,
        float $unaffected,
        Document $document
    ): string {
        if ($explicitCodTipo !== null && in_array($explicitCodTipo, ['04', '05', '06'], true)) {
            return $explicitCodTipo;
        }

        if ($igvType !== null && $igvType !== '') {
            if (in_array($igvType, ['20', '21'], true)) {
                return '05';
            }
            if (in_array($igvType, ['30', '31', '32', '33', '34', '35', '36', '37'], true)) {
                return '06';
            }

            return '04';
        }

        if ($igv > 0 || $taxable > 0) {
            return '04';
        }
        if ($exonerated > 0) {
            return '05';
        }
        if ($unaffected > 0) {
            return '06';
        }

        foreach ($document->items as $it) {
            $itType = (string) ($it->igv_type ?? '');
            if (in_array($itType, ['20', '21'], true)) {
                return '05';
            }
            if (in_array($itType, ['30', '31', '32', '33', '34', '35', '36', '37'], true)) {
                return '06';
            }
        }

        return '04';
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
