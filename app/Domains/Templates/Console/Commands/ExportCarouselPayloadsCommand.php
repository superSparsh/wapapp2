<?php

declare(strict_types=1);

namespace App\Domains\Templates\Console\Commands;

use App\Models\Template;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ExportCarouselPayloadsCommand extends Command
{
    protected $signature = 'templates:export-carousel-payloads
                            {--tenant= : Tenant ID to export from (required)}
                            {--path= : Output JSON path (default: storage/app/carousel-payloads-{tenant}.json)}';

    protected $description = 'Export carousel.cards payloads from a tenant for fast live sync (no full DB dump).';

    public function handle(): int
    {
        $tenantId = $this->option('tenant');
        if (! is_string($tenantId) || $tenantId === '') {
            $this->error('Pass --tenant=<tenant-id>.');

            return self::FAILURE;
        }

        $tenant = Tenant::query()->find($tenantId);
        if ($tenant === null) {
            $this->error("Tenant [{$tenantId}] not found.");

            return self::FAILURE;
        }

        $pathOption = $this->option('path');
        $path = is_string($pathOption) && $pathOption !== ''
            ? $pathOption
            : storage_path('app/carousel-payloads-'.$tenantId.'.json');

        tenancy()->initialize($tenant);

        try {
            $templates = Template::query()
                ->orderBy('id')
                ->get(['id', 'code', 'name', 'language', 'payload'])
                ->filter(function (Template $template): bool {
                    $carousel = $template->payload['carousel'] ?? null;
                    if (! is_array($carousel) || ! ($carousel['enabled'] ?? false)) {
                        return false;
                    }

                    $cards = $carousel['cards'] ?? [];

                    return is_array($cards) && $cards !== [];
                })
                ->values();

            $rows = $templates->map(function (Template $template): array {
                $payload = $template->payload ?? [];
                $carousel = is_array($payload['carousel'] ?? null) ? $payload['carousel'] : [];

                return [
                    'id' => $template->id,
                    'code' => $template->code,
                    'name' => $template->name,
                    'language' => $template->language,
                    'legacy_id' => isset($payload['legacy_id']) ? (int) $payload['legacy_id'] : null,
                    'legacy_uid' => $payload['legacy_uid'] ?? null,
                    'carousel' => $carousel,
                ];
            })->all();
        } finally {
            tenancy()->end();
        }

        $directory = dirname($path);
        if (! File::isDirectory($directory)) {
            File::makeDirectory($directory, 0755, true);
        }

        $payload = [
            'exported_at' => now()->toIso8601String(),
            'source_tenant_id' => $tenantId,
            'count' => count($rows),
            'templates' => $rows,
        ];

        File::put($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $this->info("Exported {$payload['count']} carousel template(s) → {$path}");

        return self::SUCCESS;
    }
}
