<?php

use App\Models\AlumniRegistrationAssistanceRequest;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('alumni:purge-claim-evidence {--days=30 : Retention window in days after resolution}', function () {
    $days = max(1, (int) $this->option('days'));
    $cutoff = now()->subDays($days);

    $expiredRequests = AlumniRegistrationAssistanceRequest::query()
        ->whereIn('status', ['reviewed', 'rejected'])
        ->whereNotNull('reviewed_at')
        ->where('reviewed_at', '<=', $cutoff)
        ->whereNull('evidence_purged_at')
        ->where(function ($query): void {
            $query->whereNotNull('id_document_path')
                ->orWhereNotNull('selfie_document_path');
        })
        ->get();

    $purgedCount = 0;

    foreach ($expiredRequests as $request) {
        $disk = $request->id_document_disk ?: 'local';
        $paths = array_values(array_filter([
            $request->id_document_path,
            $request->selfie_document_path,
        ]));

        if ($paths !== []) {
            Storage::disk($disk)->delete($paths);
        }

        $request->forceFill([
            'id_document_path' => null,
            'selfie_document_path' => null,
            'evidence_purged_at' => now(),
        ])->save();

        $purgedCount++;
    }

    $this->info("Purged identity verification files for {$purgedCount} resolved claim request(s).");
})->purpose('Purge private claim verification ID and selfie files past the RA 10173 retention window');

Schedule::command('alumni:purge-claim-evidence')->daily();
