<?php

namespace Tests\Unit\Templates;

use App\Domains\Inbox\Services\InboxOutboundService;
use App\Domains\Templates\Enums\TemplateSource;
use App\Domains\Templates\Services\BuiltinVariableCatalog;
use App\Domains\Templates\Services\TemplatePreviewService;
use App\Domains\Templates\Services\TemplateRegistryService;
use App\Domains\Templates\Support\TemplateCatalogCache;
use App\Models\Template;
use App\Models\WhatsappLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class TemplateDomainTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        TemplateCatalogCache::flush();
    }

    protected function tearDown(): void
    {
        TemplateCatalogCache::flush();
        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_builtin_variable_catalog_returns_categorized_items(): void
    {
        $catalog = app(BuiltinVariableCatalog::class)->all();

        $this->assertNotEmpty($catalog);
        $this->assertSame('$(first_name)', collect($catalog)->firstWhere('name', 'first_name')['syntax']);
    }

    public function test_template_registry_syncs_and_lists_templates(): void
    {
        $line = WhatsappLine::query()->firstOrFail();

        $this->mock(InboxOutboundService::class, function ($mock) use ($line): void {
            $mock->shouldReceive('listTemplates')
                ->once()
                ->with(\Mockery::on(fn (WhatsappLine $passedLine): bool => $passedLine->is($line)))
                ->andReturn([
                    ['code' => 'a', 'name' => 'Alpha Promo', 'language' => 'en_GB', 'category' => 'MARKETING'],
                    ['code' => 'b', 'name' => 'Beta Utility', 'language' => 'en_GB', 'category' => 'UTILITY'],
                ]);
        });

        $registry = app(TemplateRegistryService::class);
        $registry->refresh();

        $this->assertCount(2, $registry->options());
        $this->assertSame(['MARKETING', 'UTILITY'], $registry->categories());
    }

    public function test_template_registry_does_not_auto_sync_on_list_or_options(): void
    {
        $this->mock(InboxOutboundService::class, function ($mock): void {
            $mock->shouldReceive('listTemplates')->never();
        });

        $registry = app(TemplateRegistryService::class);

        $this->assertSame([], $registry->options());
        $this->assertCount(0, $registry->listForTable());
    }

    public function test_options_include_approved_templates_without_a_line(): void
    {
        Template::factory()->create([
            'name' => 'Imported Welcome',
            'code' => 'imported_welcome',
            'whatsapp_line_id' => null,
            'payload' => array_merge(Template::defaultPayload(), [
                'body' => ['text' => 'Hello $(name)'],
            ]),
        ]);

        $options = app(TemplateRegistryService::class)->options($this->testLine);

        $this->assertCount(1, $options);
        $this->assertSame('imported_welcome', $options[0]['code']);
        $this->assertSame('Hello $(name)', $options[0]['preview']['body']);
    }

    public function test_prune_cams_duplicates_keeps_local_legacy_rows(): void
    {
        Template::factory()->create([
            'name' => 'Welcome',
            'code' => 'welcome_legacy',
            'language' => 'en',
            'source' => TemplateSource::Local,
            'whatsapp_line_id' => $this->testLine->id,
        ]);

        Template::factory()->create([
            'name' => 'Welcome',
            'code' => 'CAMS_CODE_XYZ',
            'language' => 'en_GB',
            'source' => TemplateSource::Cams,
            'whatsapp_line_id' => $this->testLine->id,
        ]);

        $deleted = app(TemplateRegistryService::class)->pruneCamsDuplicatesOfLocal();

        $this->assertSame(1, $deleted);
        $this->assertDatabaseHas('templates', ['code' => 'welcome_legacy', 'source' => 'local']);
        $this->assertDatabaseMissing('templates', ['code' => 'CAMS_CODE_XYZ']);
    }

    public function test_template_preview_service_builds_preview_from_template(): void
    {
        $template = Template::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'body_preview' => 'Hello customer',
            'payload' => array_merge(Template::defaultPayload(), [
                'buttons' => [['text' => 'Shop Now', 'type' => 'url']],
            ]),
        ]);

        $preview = app(TemplatePreviewService::class)->forTemplate($template);

        $this->assertSame('Hello customer', $preview['body']);
        $this->assertSame('Shop Now', $preview['buttons'][0]['text']);
    }

    public function test_find_by_code_finds_legacy_template_on_other_or_null_line(): void
    {
        $otherLine = WhatsappLine::factory()->create([
            'is_default' => false,
        ]);

        Template::factory()->create([
            'name' => 'Legacy Promo',
            'code' => 'LEGACY_PROMO_CODE',
            'whatsapp_line_id' => $otherLine->id,
            'payload' => array_merge(Template::defaultPayload(), [
                'body' => ['text' => 'Promo body'],
            ]),
        ]);

        Template::factory()->create([
            'name' => 'Unassigned Welcome',
            'code' => 'LEGACY_NULL_LINE',
            'whatsapp_line_id' => null,
            'payload' => array_merge(Template::defaultPayload(), [
                'body' => ['text' => 'Welcome body'],
            ]),
        ]);

        $registry = app(TemplateRegistryService::class);

        // Default line is $this->testLine - still resolve templates on another / null line.
        $this->assertNotNull($registry->findByCode('LEGACY_PROMO_CODE', $this->testLine));
        $this->assertNotNull($registry->findByCode('LEGACY_NULL_LINE', $this->testLine));

        $preview = app(TemplatePreviewService::class)->forCode('LEGACY_PROMO_CODE');
        $this->assertSame('Promo body', $preview['body']);
        $this->assertNotSame('Template preview unavailable.', $preview['body']);
    }

    public function test_preview_resolves_relative_legacy_media_url(): void
    {
        config(['legacy-migration.app_url' => 'https://legacy.example.test']);

        $template = Template::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'payload' => array_merge(Template::defaultPayload(), [
                'header' => [
                    'type' => 'image',
                    'text' => '',
                    'media_path' => null,
                    'media_url' => '/upload/images/promo.jpg',
                    'use_url' => true,
                ],
                'body' => ['text' => 'With image'],
            ]),
        ]);

        $preview = app(TemplatePreviewService::class)->forTemplate($template);

        $this->assertSame('https://legacy.example.test/upload/images/promo.jpg', $preview['header_image']);
    }

    public function test_carousel_preview_resolves_card_media_urls(): void
    {
        $template = Template::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'category' => 'MARKETING',
            'payload' => array_merge(Template::defaultPayload(), [
                'carousel' => [
                    'enabled' => true,
                    'body' => 'Pick a deal',
                    'cards' => [
                        [
                            'header' => 'IMAGE',
                            'body' => 'Card one',
                            'media_path' => 'templates/headers/card-one.jpg',
                            'media_url' => '',
                            'buttons' => [['text' => 'Buy', 'type' => 'QUICK_REPLY', 'url' => '']],
                        ],
                        [
                            'header' => 'VIDEO',
                            'body' => 'Card two',
                            'media_path' => null,
                            'media_url' => 'https://cdn.example.test/card-two.mp4',
                            'buttons' => [['text' => 'Buy', 'type' => 'QUICK_REPLY', 'url' => '']],
                        ],
                    ],
                ],
                'body' => ['text' => 'Pick a deal', 'samples' => []],
            ]),
        ]);

        $preview = app(TemplatePreviewService::class)->forTemplate($template);

        $this->assertTrue($preview['is_carousel']);
        $this->assertSame('none', $preview['header_type']);
        $this->assertCount(2, $preview['carousel_cards']);
        $this->assertSame(
            route('templates.media.show', ['path' => 'templates/headers/card-one.jpg']),
            $preview['carousel_cards'][0]['media_url'],
        );
        $this->assertSame('https://cdn.example.test/card-two.mp4', $preview['carousel_cards'][1]['media_url']);

        $options = app(TemplateRegistryService::class)->options($this->testLine);
        $row = collect($options)->firstWhere('code', $template->code);

        $this->assertNotNull($row);
        $this->assertTrue($row['preview']['is_carousel']);
        $this->assertCount(2, $row['preview']['carousel_cards']);
        $this->assertSame(
            route('templates.media.show', ['path' => 'templates/headers/card-one.jpg']),
            $row['preview']['carousel_cards'][0]['media_url'],
        );
        $this->assertSame('https://cdn.example.test/card-two.mp4', $row['preview']['carousel_cards'][1]['media_url']);
    }

    public function test_carousel_preview_prefers_public_https_over_local_path(): void
    {
        $template = Template::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'payload' => array_merge(Template::defaultPayload(), [
                'carousel' => [
                    'enabled' => true,
                    'body' => 'Offers',
                    'cards' => [
                        [
                            'header' => 'IMAGE',
                            'body' => 'Card',
                            'media_path' => 'templates/headers/local.jpg',
                            'media_url' => 'https://cdn.example.test/remote.jpg',
                            'buttons' => [['text' => 'Go', 'type' => 'URL', 'url' => 'https://example.test']],
                        ],
                    ],
                ],
            ]),
        ]);

        $preview = app(TemplatePreviewService::class)->forTemplate($template);

        $this->assertSame(
            'https://cdn.example.test/remote.jpg',
            $preview['carousel_cards'][0]['media_url'],
        );
    }
}
