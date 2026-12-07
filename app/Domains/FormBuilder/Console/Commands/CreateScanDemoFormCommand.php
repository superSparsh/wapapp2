<?php

declare(strict_types=1);

namespace App\Domains\FormBuilder\Console\Commands;

use App\Models\Tenant;
use Database\Seeders\FormBuilderScanDemoSeeder;
use Illuminate\Console\Command;

class CreateScanDemoFormCommand extends Command
{
    protected $signature = 'form-builder:scan-demo
                            {tenant : Tenant ID that should own the demo form}';

    protected $description = 'Create/update the public Scan demo form and print its URL';

    public function handle(): int
    {
        $tenantId = (string) $this->argument('tenant');
        $tenant = Tenant::query()->find($tenantId);

        if ($tenant === null) {
            $this->error("Tenant [{$tenantId}] not found.");

            return self::FAILURE;
        }

        tenancy()->initialize($tenant);

        try {
            $seeder = new FormBuilderScanDemoSeeder;
            $seeder->setCommand($this);
            $seeder->run();
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }

        $this->line('Open that URL, tap Scan, and capture/upload a business card.');
        $this->line('Requires FORM_OCR_PYTHON_URL + an active AI Settings key (OpenAI / Gemini / Tittu).');

        return self::SUCCESS;
    }
}
