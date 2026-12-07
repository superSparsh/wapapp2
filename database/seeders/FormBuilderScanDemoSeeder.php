<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\FormBuilder\Enums\FieldType;
use App\Domains\FormBuilder\Enums\FormStatus;
use App\Models\SignupForm;
use App\Models\WhatsappLine;
use Illuminate\Database\Seeder;

/**
 * Creates/updates a public demo form for testing Scan (business card OCR).
 *
 * Run inside a tenant context, e.g.:
 *   php artisan tenants:run db:seed --option="--class=FormBuilderScanDemoSeeder"
 * or:
 *   php artisan form-builder:scan-demo {tenant}
 */
class FormBuilderScanDemoSeeder extends Seeder
{
    public const SLUG = 'scan-demo';

    public function run(): void
    {
        $line = WhatsappLine::query()->where('is_default', true)->first()
            ?? WhatsappLine::query()->first();

        if ($line === null) {
            $this->command?->warn('No WhatsApp line found; skip FormBuilderScanDemoSeeder.');

            return;
        }

        $fields = array_merge(
            [
                [
                    'type' => FieldType::Header->value,
                    'label' => 'Header',
                    'required' => false,
                    'placeholder' => '',
                    'text' => 'Scan a business card to auto-fill',
                ],
                [
                    'type' => FieldType::Paragraph->value,
                    'label' => 'Paragraph',
                    'required' => false,
                    'placeholder' => '',
                    'text' => 'Tap Scan, capture or upload a card, then submit.',
                ],
            ],
            FieldType::defaultFields(),
            [
                [
                    'type' => FieldType::Input->value,
                    'label' => 'Email',
                    'name' => 'email',
                    'required' => false,
                    'placeholder' => 'Email',
                    'text' => '',
                ],
                [
                    'type' => FieldType::Input->value,
                    'label' => 'Company',
                    'name' => 'company',
                    'required' => false,
                    'placeholder' => 'Company',
                    'text' => '',
                ],
            ]
        );

        $form = SignupForm::query()->updateOrCreate(
            ['slug' => self::SLUG],
            [
                'name' => 'Scan Demo Form',
                'status' => FormStatus::Active,
                'whatsapp_line_id' => $line->id,
                'fields' => $fields,
                'embed_settings' => SignupForm::defaultEmbedSettings(),
                'template_id' => null,
            ]
        );

        $url = $form->publicUrl();
        $this->command?->info('Scan demo form ready: '.$url);
    }
}
