<?php

namespace Database\Seeders;

use App\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{DB, Hash};
use RuntimeException;

/**
 * Explicit, one-time setup for a new hosted installation being evaluated.
 * Never called by DatabaseSeeder; normal local DemoSeeder remains unchanged.
 */
final class ServerTrialSeeder extends Seeder
{
    public function run(): void
    {
        if (!app()->environment('production') || DB::connection()->getDriverName() !== 'mysql') {
            throw new RuntimeException('ServerTrialSeeder is for a new production MySQL/MariaDB installation only.');
        }

        $rows = DB::transaction(function () {
            // Allow existing administrators and reviewers; never mix fixtures with business data.
            if (!User::where('role', 'admin')->exists()) {
                throw new RuntimeException('Create the administrator first with php artisan flow:setup.');
            }
            if (User::whereNotIn('role', ['admin', 'reviewer'])->exists()) {
                throw new RuntimeException('Worker or unsupported accounts already exist. No trial data was created.');
            }

            foreach (['forms', 'runs', 'issues', 'kiosk_cards', 'section_leads', 'sheet_layouts', 'item_photos'] as $table) {
                if (DB::table($table)->exists()) {
                    throw new RuntimeException("Existing data in $table. No trial data was created.");
                }
            }

            // Reuse the existing synthetic checklists, with clearly separate test site names.
            (new DemoCards())->prepare(' (թեստ)');

            $workers = User::where('role', 'worker')->orderBy('id')->get();
            if ($workers->count() !== 15 || DB::table('forms')->count() !== 6) {
                throw new RuntimeException('Unexpected trial fixture counts. Rolled back.');
            }

            // Generate fresh unique PINs, rather than reusing local/demo secrets or APP_KEY-based PINs.
            $pins = [];
            $report = [];
            foreach ($workers as $worker) {
                do {
                    $pin = sprintf('%04d', random_int(0, 9999));
                } while (isset($pins[$pin]));
                $pins[$pin] = true;

                DB::table('kiosk_cards')->insert([
                    'site' => $worker->site,
                    'worker' => $worker->id,
                    'label' => $worker->name,
                    'pin_hash' => Hash::make($pin),
                ]);
                $runs = DB::table('runs')->where('assignee', $worker->id)
                    ->where('day', today()->toDateString())->count();
                if ($runs === 0) {
                    throw new RuntimeException('A trial worker has no assigned checklist. Rolled back.');
                }
                $report[] = [$worker->site, $worker->name, $pin, $runs];
            }

            return $report;
        });

        $this->command?->table(['Section', 'Test worker', 'PIN (private)', 'Runs today'], $rows);
        $this->command?->info('Created 3 test sections, 15 test workers and 6 checklists. Keep PINs private; use only for testing.');
    }
}
