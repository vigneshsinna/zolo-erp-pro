<?php

declare(strict_types=1);

namespace Modules\LensDesk;

use App\Models\Company;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class Configure extends Command
{
    protected $signature = 'lens-desk:configure {company} {mode : on or off} {--receiving}';
    protected $description = 'Opt a company into LensDesk. Optical access checks still apply.';

    public function handle(): int
    {
        $id = $this->argument('company');
        $mode = $this->argument('mode');
        if (!ctype_digit($id) || !Company::whereKey($id)->exists() || !in_array($mode, ['on', 'off'], true)) {
            $this->error('Specify an existing company ID and on or off.');
            return self::FAILURE;
        }
        DB::table('lens_desk_settings')->upsert([[
            'company_id' => $id, 'enabled' => $mode === 'on',
            'receiving' => $mode === 'on' && $this->option('receiving'),
            'created_at' => now(), 'updated_at' => now(), 'updated_by' => null,
        ]], ['company_id'], ['enabled', 'receiving', 'updated_by', 'updated_at']);
        $this->info("LensDesk $mode for company $id.");
        return self::SUCCESS;
    }
}
