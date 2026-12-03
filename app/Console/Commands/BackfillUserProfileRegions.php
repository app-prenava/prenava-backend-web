<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillUserProfileRegions extends Command
{
    protected $signature = 'prenava:backfill-user-regions {--dry-run : Preview updates without modifying records}';
    protected $description = 'Backfill missing province_code, regency_code, and district_code on user_profile using Kemendagri master regions';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $profiles = DB::table('user_profile')
            ->where(function ($q) {
                $q->whereNull('regency_code')
                    ->orWhere('regency_code', '');
            })
            ->whereNotNull('kota')
            ->where('kota', '!=', '')
            ->get(['user_profile_id', 'user_id', 'provinsi', 'kota', 'kecamatan']);

        if ($profiles->isEmpty()) {
            $this->info('Semua profil ibu hamil yang memiliki nama kota sudah terisi regency_code.');
            return self::SUCCESS;
        }

        $regencies = DB::table('regencies')->get(['code', 'province_code', 'name']);
        $regencyMap = [];
        foreach ($regencies as $reg) {
            $normalized = $this->normalizeRegionName($reg->name);
            $regencyMap[$normalized] = $reg;
            $stripped = preg_replace('/^(kota|kabupaten|kab)\s+/i', '', $normalized);
            if ($stripped && ! isset($regencyMap[$stripped])) {
                $regencyMap[$stripped] = $reg;
            }
        }

        $updated = 0;
        $skipped = 0;

        foreach ($profiles as $profile) {
            $normalizedKota = $this->normalizeRegionName($profile->kota);
            $strippedKota = preg_replace('/^(kota|kabupaten|kab)\s+/i', '', $normalizedKota);

            $matchedRegency = $regencyMap[$normalizedKota] ?? $regencyMap[$strippedKota] ?? null;

            if (! $matchedRegency) {
                $skipped++;
                continue;
            }

            $districtCode = null;
            if (! empty($profile->kecamatan)) {
                $normalizedKec = $this->normalizeRegionName($profile->kecamatan);
                $district = DB::table('districts')
                    ->where('regency_code', $matchedRegency->code)
                    ->get(['code', 'name'])
                    ->first(function ($d) use ($normalizedKec) {
                        return $this->normalizeRegionName($d->name) === $normalizedKec;
                    });
                $districtCode = $district?->code;
            }

            if ($dryRun) {
                $this->line("[DRY-RUN] user_id={$profile->user_id} kota='{$profile->kota}' -> regency_code={$matchedRegency->code}, province_code={$matchedRegency->province_code}, district_code=" . ($districtCode ?? 'null'));
            } else {
                DB::table('user_profile')
                    ->where('user_profile_id', $profile->user_profile_id)
                    ->update([
                        'province_code' => $matchedRegency->province_code,
                        'regency_code'  => $matchedRegency->code,
                        'district_code' => $districtCode,
                    ]);
            }
            $updated++;
        }

        $this->info("Selesai: {$updated} profil cocok" . ($dryRun ? ' (dry-run)' : ' diperbarui') . ", {$skipped} tidak cocok.");
        return self::SUCCESS;
    }

    private function normalizeRegionName(?string $name): string
    {
        $clean = strtolower(trim((string) $name));
        $clean = preg_replace('/\s+/', ' ', $clean);
        return $clean ?? '';
    }
}
