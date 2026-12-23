<?php

namespace App\Support;

/**
 * Dispatch details of a sales invoice (Tally's "Dispatch Details" box) and its e-Way Bill number.
 * The transport fields also feed the e-Way Bill: vehicle no., transporter ID, LR/RR no. and distance.
 */
class DispatchDetails
{
    /** Saved with the invoice from POS and Edit Invoice. */
    public const FIELDS = [
        'delivery_note_no', 'dispatch_doc_no', 'dispatched_through', 'destination', 'carrier_name', 'transporter_id',
        'lr_rr_no', 'lr_rr_date', 'vehicle_no', 'transport_distance_km',
    ];

    /** Given by the GST portal after the e-Way Bill is made; recorded on the invoice afterwards. */
    public const EWAY_FIELDS = ['eway_bill_no', 'eway_bill_date', 'eway_bill_valid_until'];

    public const MODES = ['Road', 'Rail', 'Air', 'Ship', 'Courier', 'By Hand'];

    public static function rules(): array
    {
        return [
            'delivery_note_no' => ['nullable', 'string', 'max:100'],
            'dispatch_doc_no' => ['nullable', 'string', 'max:100'],
            'dispatched_through' => ['nullable', 'string', 'max:60'],
            'destination' => ['nullable', 'string', 'max:120'],
            'carrier_name' => ['nullable', 'string', 'max:120'],
            // A transporter's GSTIN or the 15-character TRANSIN the portal gives an unregistered transporter.
            'transporter_id' => ['nullable', 'string', 'regex:/^\s*[0-9]{2}[0-9A-Za-z]{13}\s*$/'],
            'lr_rr_no' => ['nullable', 'string', 'max:60'],
            'lr_rr_date' => ['nullable', 'date'],
            'vehicle_no' => ['nullable', 'string', 'max:20'],
            'transport_distance_km' => ['nullable', 'integer', 'min:0', 'max:4000'],
        ];
    }

    public static function ewayRules(): array
    {
        return [
            'eway_bill_no' => ['nullable', 'regex:/^\s*[0-9]{4}\s?[0-9]{4}\s?[0-9]{4}\s*$/'],
            'eway_bill_date' => ['nullable', 'required_with:eway_bill_no', 'date'],
            'eway_bill_valid_until' => ['nullable', 'date', 'after_or_equal:eway_bill_date'],
        ];
    }

    public static function messages(): array
    {
        return [
            'transporter_id.regex' => 'Transporter ID must be the transporter\'s 15-character GSTIN or TRANSIN.',
            'eway_bill_no.regex' => 'e-Way Bill number has 12 digits.',
            'eway_bill_date.required_with' => 'Enter the date the e-Way Bill was made.',
            'eway_bill_valid_until.after_or_equal' => 'Valid until cannot be before the e-Way Bill date.',
        ];
    }

    /** Only the dispatch fields in $data, trimmed, with blanks as null. */
    public static function clean(array $data, array $fields = self::FIELDS): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $value = $data[$field];
            $value = is_string($value) ? trim(preg_replace('/\s+/', ' ', $value)) : $value;
            $value = $value === '' ? null : $value;
            if ($value !== null) {
                $value = match ($field) {
                    'vehicle_no' => strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string) $value)) ?: null,
                    'transporter_id' => strtoupper((string) $value),
                    'eway_bill_no' => preg_replace('/\D/', '', (string) $value),
                    'transport_distance_km' => (int) $value,
                    'lr_rr_date' => \Illuminate\Support\Carbon::parse($value)->format('Y-m-d'),
                    'eway_bill_date', 'eway_bill_valid_until' => \Illuminate\Support\Carbon::parse($value)->format('Y-m-d H:i:s'),
                    default => $value,
                };
            }
            $out[$field] = $value;
        }

        return $out;
    }

    /** e-Way Bill transport mode: 1 Road, 2 Rail, 3 Air, 4 Ship. Courier and by hand go by road. */
    public static function transportMode(?string $through): int
    {
        $through = strtolower((string) $through);

        return match (true) {
            str_contains($through, 'rail') || str_contains($through, 'train') => 2,
            str_contains($through, 'air') || str_contains($through, 'flight') => 3,
            str_contains($through, 'ship') || str_contains($through, 'sea') || str_contains($through, 'vessel') => 4,
            default => 1,
        };
    }
}
