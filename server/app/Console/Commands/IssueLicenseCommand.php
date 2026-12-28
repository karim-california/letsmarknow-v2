<?php

namespace App\Console\Commands;

use App\Models\License;
use App\Models\Plan;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

class IssueLicenseCommand extends Command
{
    protected $signature = 'license:issue {--plan=pro} {--seats=1} {--expires=}';

    protected $description = 'Issue a license code (printed once; only its sha256 hash is stored)';

    public function handle(): int
    {
        $planKey = (string) $this->option('plan');
        $knownPlans = Plan::pluck('key')->all() ?: ['free', 'pro', 'team', 'lifetime'];
        if (! in_array($planKey, $knownPlans, true)) {
            $this->error("Unknown plan '{$planKey}'. Known plans: ".implode(', ', $knownPlans));

            return self::FAILURE;
        }

        $seats = (int) $this->option('seats');
        if ($seats < 1) {
            $this->error('--seats must be at least 1.');

            return self::FAILURE;
        }

        $expiresAt = null;
        if ($this->option('expires')) {
            try {
                $expiresAt = Carbon::parse((string) $this->option('expires'));
            } catch (Throwable) {
                $this->error('--expires must be a valid date, e.g. --expires=2027-12-31.');

                return self::FAILURE;
            }
        }

        do {
            $code = 'LMNL-'.$this->group().'-'.$this->group().'-'.$this->group();
            $codeHash = hash('sha256', $code);
        } while (License::where('code_hash', $codeHash)->exists());

        License::create([
            'code_hash' => $codeHash,
            'plan_key' => $planKey,
            'seats' => $seats,
            'status' => 'issued',
            'expires_at' => $expiresAt,
        ]);

        $this->info("License issued for plan '{$planKey}' ({$seats} seat(s))".($expiresAt ? ", expires {$expiresAt->toDateString()}" : '').'.');
        $this->line('License code: '.$code);
        $this->warn('This code is shown only once. Only its hash is stored.');

        return self::SUCCESS;
    }

    private function group(): string
    {
        // Unambiguous alphabet: no 0/O, 1/I/L lookalikes.
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $group = '';
        for ($i = 0; $i < 4; $i++) {
            $group .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $group;
    }
}
