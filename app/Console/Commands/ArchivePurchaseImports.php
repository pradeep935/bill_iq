<?php

namespace App\Console\Commands;

use App\Models\PurchaseImport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ArchivePurchaseImports extends Command
{
    protected $signature = 'purchase-imports:archive {business : Company ID} {--purge : Remove archived originals from the active store after retention}';

    protected $description = 'Copy submitted originals, review and audit to a separate private archive and verify checksums';

    public function handle(): int
    {
        $business = (int) $this->argument('business');
        $disk = config('purchase_imports.archive');
        if ($business < 1 || ! $disk || in_array($disk, ['local', 'public']) || ! config("filesystems.disks.$disk") ||
            config("filesystems.disks.$disk.visibility") !== 'private') {
            $this->error('Choose a business and configure a separate, explicitly private archive disk.');

            return self::FAILURE;
        }
        $days = (int) PurchaseImport::options($business)['retention_days'];
        $purge = $this->option('purge');
        if ($purge && ($days < 1 || ! $this->confirm("Remove verified copies older than $days days from active storage for business $business?"))) {
            return self::FAILURE;
        }
        $active = Storage::disk('local');
        $backup = Storage::disk($disk);
        PurchaseImport::where('business_id', $business)->whereNull('purged_at')
            ->when($purge, fn ($query) => $query->where('status', 'submitted')->where('completed_at', '<', now()->subDays($days)))
            ->chunkById(10, function ($rows) use ($business, $purge, $active, $backup) {
                foreach ($rows as $bill) {
                    $prefix = "purchase-archive/$business/$bill->id/";
                    $events = DB::table('purchase_import_events')
                        ->where('business_id', $business)->where('import_id', $bill->id)->get();
                    $json = json_encode(['bill' => $bill->getAttributes(), 'events' => $events], JSON_THROW_ON_ERROR);
                    $write = function (string $name, string $bytes) use ($prefix, $backup) {
                        $path = $prefix.$name;
                        if (! $backup->put($path, $bytes, 'private') || hash('sha256', $bytes) !== hash('sha256', $backup->get($path) ?? '')) {
                            throw new \RuntimeException('Archive checksum failed.');
                        }
                    };
                    foreach ($bill->files as $i => $file) {
                        if (! str_starts_with($file['path'], "purchase-imports/$business/")) {
                            throw new \RuntimeException('Unexpected storage key.');
                        }
                        $bytes = $active->get($file['path']);
                        if (! $bytes) {
                            throw new \RuntimeException('Missing original. Restore it before archival.');
                        }
                        $write($i.'.'.$file['ext'], $bytes);
                    }
                    $write(hash('sha256', $json).'.json', $json);
                    if ($purge) {
                        if (! $active->delete(array_column($bill->files, 'path'))) {
                            throw new \RuntimeException('Active file removal incomplete.');
                        }
                        $bill->update(['purged_at' => now(), 'extraction' => null, 'review' => null]);
                        PurchaseImport::record($business, null, 'Archived after retention', $bill->id);
                    }
                    $this->line('Verified import #'.$bill->id);
                }
            });

        return self::SUCCESS;
    }
}
