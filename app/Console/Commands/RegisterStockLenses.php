<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Ai\Knowledge\IndustryContextResolver;
use App\Services\Commercial\CommercialPermission;
use App\Services\Optical\StockLensRegistration;
use App\Services\Platform\CompanyContextResolver;
use Illuminate\Console\Command;

final class RegisterStockLenses extends Command
{
    protected $signature = 'optical:register-stock {company} {actor} {branch} {year} {--apply= : Digest from preview} {--report= : New preview CSV path}';
    protected $description = 'Preview or register verified finished stock lenses without changing product SKUs';

    public function handle(CompanyContextResolver $resolver, CommercialPermission $permissions,
        IndustryContextResolver $industry, StockLensRegistration $registration): int
    {
        $actor = (int) $this->argument('actor');
        $context = $resolver->resolve($actor, (int) $this->argument('company'), (int) $this->argument('branch'), (int) $this->argument('year'));
        $permissions->assert('products-edit', $context, $actor);
        if (!$industry->isOptical($context)) {
            $this->error('Optical industry setup required.');
            return self::FAILURE;
        }
        $apply = $this->option('apply');
        if ($apply !== null) $resolver->assertWriteAllowed($context, $actor);
        $file = $report = null;
        if ($path = $this->option('report')) {
            if ($apply !== null || !($file = @fopen($path, 'xb'))) {
                $this->error('Use a new writable CSV path in preview mode.');
                return self::FAILURE;
            }
            fputcsv($file, ['Product ID', 'SKU', 'Product', 'Status', 'SPH', 'CYL', 'ADD', 'Eye'], ',', '"', '');
            $report = static function ($p, $status, $spec) use ($file) {
                $safe = static fn ($s) => preg_match('/^\s*[=+@-]/', (string) $s) ? "'".$s : $s;
                fputcsv($file, [$p->id, $safe($p->code), $safe($p->name), $status, $spec['sph'] ?? '',
                    $spec['cyl'] ?? '', $spec['addition'] ?? '', $spec['lr'] ?? ''], ',', '"', '');
            };
        }
        try {
            $result = $registration->run($context, $actor, $apply, $report);
        } finally {
            if ($file) fclose($file);
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}
