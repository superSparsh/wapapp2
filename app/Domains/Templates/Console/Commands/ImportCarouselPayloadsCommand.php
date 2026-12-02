<?php

declare(strict_types=1);

namespace App\Domains\Templates\Console\Commands;

use App\Models\Template;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ImportCarouselPayloadsCommand extends Command
{
    protected $signature = 'templates:import-carousel-payloads
                            {path : Path to carousel-payloads JSON from templates:export-carousel-payloads}
                            {--tenant= : Tenant ID to update (defaults to source_tenant_id from file)}
                            {--dry-run : Show matches without writing}
                            {--force : Overwrite carousel even if cards already exist}';

    protected $description = 'Import carousel.cards into matching tenant templates (by legacy_id, then code, then name+language).';

    public function handle(): int
    {
        $path = (string) $this->argument('path');
        if (! File::isFile($path)) {
            $this->error("File not found: {$path}");

            return self::FAILURE;
        }

        $decoded = json_decode(File::get($path), true);
        if (! is_array($decoded) || ! is_array($decoded['templates'] ?? null)) {
            $this->error('Invalid JSON: expected { templates: [...] }.');

            return self::FAILURE;
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = array_values(array_filter(
            $decoded['templates'],
            static fn (mixed $row): bool => is_array($row)
        ));

        $tenantOption = $this->option('tenant');
        $tenantId = is_string($tenantOption) && $tenantOption !== ''
            ? $tenantOption
            : (is_string($decoded['source_tenant_id'] ?? null) ? $decoded['source_tenant_id'] : null);

        if ($tenantId === null || $tenantId === '') {
            $this->error('Pass --tenant=<tenant-id> (file has no source_tenant_id).');

            return self::FAILURE;
        }

        $tenant = Tenant::query()->find($tenantId);
        if ($tenant === null) {
            $this->error("Tenant [{$tenantId}] not found.");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        $updated = 0;
        $skipped = 0;
        $missing = 0;

        tenancy()->initialize($tenant);

        try {
            foreach ($rows as $row) {
                $carousel = $row['carousel'] ?? null;
                if (! is_array($carousel)) {
                    $skipped++;
                    $this->warn('Skip row without carousel object.');

                    continue;
                }

                $cards = $carousel['cards'] ?? [];
                if (! is_array($cards) || $cards === []) {
                    $skipped++;
                    $this->warn(sprintf(
                        'Skip %s — empty cards.',
                        $this->rowLabel($row)
                    ));

                    continue;
                }

                $template = $this->findTemplate($row);
                if ($template === null) {
                    $missing++;
                    $this->warn(sprintf('No match for %s', $this->rowLabel($row)));

                    continue;
                }

                $payload = $template->payload ?? [];
                $existingCards = data_get($payload, 'carousel.cards');
                $hasCards = is_array($existingCards) && $existingCards !== [];

                if ($hasCards && ! $force) {
                    $skipped++;
                    $this->line("Skip template #{$template->id} — carousel cards already present (use --force).");

                    continue;
                }

                $payload['carousel'] = array_replace_recursive(
                    is_array($payload['carousel'] ?? null) ? $payload['carousel'] : [],
                    [
                        'enabled' => true,
                        'body' => $carousel['body'] ?? ($payload['carousel']['body'] ?? ($payload['body']['text'] ?? '')),
                        'cards' => $cards,
                    ]
                );

                if ($dryRun) {
                    $updated++;
                    $this->line(sprintf(
                        '[dry-run] Would update template #%d (%s) — %d card(s)',
                        $template->id,
                        $template->name ?? $template->code ?? 'unnamed',
                        count($cards)
                    ));

                    continue;
                }

                $template->payload = $payload;
                $template->save();
                $updated++;
                $this->line(sprintf(
                    'Updated template #%d (%s) — %d card(s)',
                    $template->id,
                    $template->name ?? $template->code ?? 'unnamed',
                    count($cards)
                ));
            }
        } finally {
            tenancy()->end();
        }

        $prefix = $dryRun ? '[dry-run] ' : '';
        $this->info("{$prefix}Done on tenant [{$tenantId}]: {$updated} updated, {$skipped} skipped, {$missing} missing.");

        return $missing > 0 && $updated === 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param  array<string, mixed>  $row */
    private function findTemplate(array $row): ?Template
    {
        $legacyId = isset($row['legacy_id']) ? (int) $row['legacy_id'] : 0;
        if ($legacyId > 0) {
            $match = Template::query()
                ->where('payload->legacy_id', $legacyId)
                ->first();
            if ($match !== null) {
                return $match;
            }
        }

        $code = is_string($row['code'] ?? null) ? trim($row['code']) : '';
        if ($code !== '') {
            $match = Template::query()->where('code', $code)->first();
            if ($match !== null) {
                return $match;
            }
        }

        $name = is_string($row['name'] ?? null) ? trim($row['name']) : '';
        $language = is_string($row['language'] ?? null) ? trim($row['language']) : '';
        if ($name !== '' && $language !== '') {
            return Template::query()
                ->where('name', $name)
                ->where('language', $language)
                ->first();
        }

        if ($name !== '') {
            return Template::query()->where('name', $name)->first();
        }

        return null;
    }

    /** @param  array<string, mixed>  $row */
    private function rowLabel(array $row): string
    {
        $parts = [];
        if (isset($row['legacy_id'])) {
            $parts[] = 'legacy_id='.$row['legacy_id'];
        }
        if (filled($row['code'] ?? null)) {
            $parts[] = 'code='.$row['code'];
        }
        if (filled($row['name'] ?? null)) {
            $parts[] = 'name='.$row['name'];
        }

        return $parts !== [] ? implode(' ', $parts) : 'unknown row';
    }
}
