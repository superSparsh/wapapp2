<?php

declare(strict_types=1);

namespace Tests\Unit\Templates;

use App\Domains\Templates\Enums\VariableDataType;
use App\Domains\Templates\Services\TemplateBuilderService;
use App\Models\Template;
use App\Models\Variable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

final class SyncHeaderVariablesTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    #[Test]
    public function document_header_media_variable_is_created_as_pdf(): void
    {
        $template = Template::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'payload' => array_replace_recursive(Template::defaultPayload(), [
                'header' => [
                    'type' => 'document',
                    'media_url' => '$(invoice_pdf)',
                    'use_url' => true,
                    'doc_name' => 'invoice.pdf',
                ],
            ]),
        ]);

        app(TemplateBuilderService::class)->syncHeaderVariables($template);

        $variable = Variable::query()->where('name', 'invoice_pdf')->first();

        $this->assertNotNull($variable);
        $this->assertSame(VariableDataType::Pdf, $variable->data_type);
        $this->assertTrue(
            $template->variables()
                ->where('variables.id', $variable->id)
                ->wherePivot('placement', 'header')
                ->exists()
        );
    }
}
