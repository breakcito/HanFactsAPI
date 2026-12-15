<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDespatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('related_documents') && is_array($this->input('related_documents'))) {
            $docs = $this->input('related_documents');
            foreach ($docs as &$doc) {
                if (empty($doc['number']) && (! empty($doc['series']) || ! empty($doc['correlative']))) {
                    $doc['number'] = trim(($doc['series'] ?? '').'-'.($doc['correlative'] ?? ''));
                }
                if (empty($doc['type_code']) && ! empty($doc['document_type'])) {
                    $doc['type_code'] = $doc['document_type'];
                }
            }
            $this->merge(['related_documents' => $docs]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $typeCode = (string) ($this->input('type_code') ?: '09');
        $isTransportist = $typeCode === '31';

        return [
            'company_id' => [
                'required',
                'uuid',
                Rule::exists('companies', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true)
                    ->when(! $this->user()?->isSuperAdmin(), function ($query) {
                        return $query->where('user_id', $this->user()?->id);
                    }),
            ],
            'is_test' => ['nullable', 'boolean'],
            'test_mode' => ['nullable', 'boolean'],
            'is_production' => ['nullable', 'boolean'],
            'type_code' => ['nullable', 'string', 'in:09,31'],
            'establishment_code' => ['nullable', 'string', 'size:4'],
            'external_id' => ['nullable', 'string', 'max:100'],
            'series' => ['required', 'string', 'size:4', 'regex:/^[TV][A-Z0-9]{3}$/i'],
            'correlative' => [
                'required',
                'integer',
                'min:1',
                Rule::unique('despatches')->where(function ($query) use ($typeCode) {
                    return $query->where('company_id', $this->input('company_id'))
                        ->where('type_code', $typeCode)
                        ->where('series', strtoupper($this->input('series', '')));
                }),
            ],
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'issue_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'transfer_date' => ['required', 'date_format:Y-m-d'],
            'delivery_date' => ['nullable', 'date_format:Y-m-d'],
            'transport_mode' => [$isTransportist ? 'nullable' : 'required', 'string', 'in:01,02'],
            'transfer_reason' => [$isTransportist ? 'nullable' : 'required', 'string', 'max:5'],
            'transfer_description' => ['nullable', 'string', 'max:255'],
            'total_weight' => ['required', 'numeric', 'min:0.001'],
            'weight_unit' => ['required', 'string', 'in:KGM,TNE'],
            'packages_count' => ['required', 'integer', 'min:1'],

            // Destinatario
            'recipient' => ['required', 'array'],
            'recipient.doc_type' => ['required', 'string', 'in:1,4,6,7'],
            'recipient.doc_number' => ['required', 'string', 'max:15'],
            'recipient.name' => ['required', 'string', 'max:255'],
            'recipient.address' => ['nullable', 'string', 'max:255'],
            'recipient.email' => ['nullable', 'email', 'max:255'],

            // Remitente (obligatorio para GRE Transportista 31)
            'shipper' => [$isTransportist ? 'required' : 'nullable', 'array'],
            'shipper.doc_type' => [$isTransportist ? 'required' : 'nullable', 'string', 'in:1,4,6,7'],
            'shipper.doc_number' => [$isTransportist ? 'required' : 'nullable', 'string', 'max:15'],
            'shipper.name' => [$isTransportist ? 'required' : 'nullable', 'string', 'max:255'],
            'shipper.address' => ['nullable', 'string', 'max:255'],

            // Proveedor / Tercero (GRE 09 motivo Compra 02)
            'supplier' => ['nullable', 'array'],
            'supplier.doc_type' => ['nullable', 'string', 'in:1,4,6,7'],
            'supplier.doc_number' => ['required_with:supplier', 'string', 'max:15'],
            'supplier.name' => ['required_with:supplier', 'string', 'max:255'],

            // Puntos de partida y llegada
            'origin' => ['required', 'array'],
            'origin.ubigeo' => ['required', 'string', 'size:6'],
            'origin.address' => ['required', 'string', 'max:255'],
            'origin.ruc' => ['nullable', 'string', 'size:11'],
            'origin.cod_local' => ['nullable', 'string', 'max:10'],
            'destination' => ['required', 'array'],
            'destination.ubigeo' => ['required', 'string', 'size:6'],
            'destination.address' => ['required', 'string', 'max:255'],
            'destination.ruc' => ['nullable', 'string', 'size:11'],
            'destination.cod_local' => ['nullable', 'string', 'max:10'],

            // Transportista público (GRE 09 modalidad 01)
            'carrier' => $isTransportist ? ['nullable', 'array'] : ['nullable', 'array', 'required_if:transport_mode,01'],
            'carrier.doc_type' => ['nullable', 'string', 'in:6'],
            'carrier.doc_number' => ['required_with:carrier', 'string', 'max:15'],
            'carrier.name' => ['required_with:carrier', 'string', 'max:255'],
            'carrier.mtc' => ['nullable', 'string', 'max:50'],

            // Conductor y Vehículo (obligatorio en GRE 09 modalidad 02 y en GRE 31)
            'driver' => $isTransportist ? ['required', 'array'] : ['nullable', 'array', 'required_if:transport_mode,02'],
            'driver.doc_type' => ['nullable', 'string', 'in:1,4,7'],
            'driver.doc_number' => ['required_with:driver', 'string', 'max:15'],
            'driver.name' => ['required_with:driver', 'string', 'max:255'],
            'driver.license' => ['required_with:driver', 'string', 'max:50'],

            'vehicle' => $isTransportist ? ['required', 'array'] : ['nullable', 'array', 'required_if:transport_mode,02'],
            'vehicle.plate' => ['required_with:vehicle', 'string', 'max:20'],
            'vehicle.secondary_plate' => ['nullable', 'string', 'max:20'],
            'vehicle.certificate' => ['nullable', 'string', 'max:100'],
            'vehicle_certificate' => ['nullable', 'string', 'max:100'],

            // Campos específicos GRE Transportista (31) / Indicadores SUNAT
            'freight_payer' => ['nullable', 'string', 'in:remitente,subcontratador,tercero'],
            'subcontractor' => ['nullable', 'array'],
            'subcontractor.doc_type' => ['required_with:subcontractor', 'string', 'in:1,4,6,7'],
            'subcontractor.doc_number' => ['required_with:subcontractor', 'string', 'max:15'],
            'subcontractor.name' => ['required_with:subcontractor', 'string', 'max:255'],
            'indicators' => ['nullable', 'array'],
            'indicators.*' => ['string', 'max:100'],
            'mtc' => ['nullable', 'string', 'max:50'],

            'company_logo' => ['nullable', 'string'],
            'observations' => ['nullable', 'string'],
            'is_referential_weight' => ['nullable', 'boolean'],

            // Documentos Relacionados
            'related_documents' => ['nullable', 'array'],
            'related_documents.*.type_code' => ['nullable', 'string'],
            'related_documents.*.number' => ['nullable', 'string'],
            'related_documents.*.series' => ['nullable', 'string'],
            'related_documents.*.correlative' => ['nullable'],
            'related_documents.*.supplier_ruc' => ['nullable', 'string'],
            'related_documents.*.supplier_name' => ['nullable', 'string'],

            // Items
            'items' => ['required', 'array', 'min:1'],
            'items.*.internal_code' => ['nullable', 'string', 'max:50'],
            'items.*.description' => ['required', 'string', 'max:500'],
            'items.*.unit_code' => ['required', 'string', 'max:5'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.0001'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_id.required' => 'El identificador de la empresa emisora es obligatorio.',
            'company_id.exists' => 'La empresa emisora especificada no existe o no pertenece a su usuario.',
            'series.regex' => 'La serie debe comenzar con T o V y tener 4 caracteres alfanuméricos.',
            'correlative.unique' => 'Ya existe una guía emitida con esta serie y correlativo para esta empresa.',
            'carrier.required_if' => 'Los datos de la empresa de transporte son obligatorios para transporte público (01).',
            'driver.required' => 'Los datos del conductor son obligatorios para la GRE Transportista (31).',
            'driver.required_if' => 'Los datos del conductor son obligatorios para transporte privado (02).',
            'vehicle.required' => 'Los datos del vehículo son obligatorios para la GRE Transportista (31).',
            'vehicle.required_if' => 'Los datos del vehículo son obligatorios para transporte privado (02).',
            'shipper.required' => 'Los datos del remitente (shipper) son obligatorios para la GRE Transportista (31).',
        ];
    }
}
