<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class PurchaseImport extends Model
{
    protected $guarded = [];

    protected $hidden = ['files', 'fingerprint', 'request_key'];

    protected $casts = ['files' => 'array', 'extraction' => 'array', 'review' => 'array', 'duplicate' => 'boolean'];

    public static function options(int $business): array
    {
        $options = DB::table('purchase_import_settings')->where('business_id', $business)->value('options');

        return array_replace(config('purchase_imports.defaults'), json_decode($options ?: '{}', true));
    }

    public static function record(int $business, ?int $actor, string $event, ?int $id = null, array $details = []): void
    {
        DB::table('purchase_import_events')->insert([
            'business_id' => $business, 'user_id' => $actor, 'import_id' => $id, 'event' => $event,
            'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
        if ($id && in_array($event, ['Ready for review', 'Processing failed', 'Duplicate detected', 'Products created', 'Submitted', 'Processing successful'])) {
            OrderNotification::withoutEvents(fn () => OrderNotification::create(['business_id' => $business, 'document_type' => 'purchase_import',
                'document_id' => $id, 'event_name' => $event, 'channel' => 'in_app', 'payload_json' => ['import_id' => $id]]));
        }
    }
}
