<?php

declare(strict_types=1);

namespace Tests\Unit\FormBuilder;

use App\Domains\FormBuilder\Services\FormImageOcrService;
use Tests\TestCase;

class FormImageOcrServiceTest extends TestCase
{
    public function test_parse_response_accepts_json_object(): void
    {
        $service = app(FormImageOcrService::class);

        $parsed = $service->parseResponse(<<<'JSON'
{
  "first_name": "Priya",
  "last_name": "Sharma",
  "phone": "919876543210",
  "email": "priya@example.com"
}
JSON);

        $this->assertSame('Priya', $parsed['first_name']);
        $this->assertSame('Sharma', $parsed['last_name']);
        $this->assertSame('919876543210', $parsed['phone']);
        $this->assertSame('priya@example.com', $parsed['email']);
    }

    public function test_parse_response_falls_back_to_legacy_key_value_pairs(): void
    {
        $service = app(FormImageOcrService::class);

        $parsed = $service->parseResponse('first_name: "Asha", phone: "918888877777"');

        $this->assertSame('Asha', $parsed['first_name']);
        $this->assertSame('918888877777', $parsed['phone']);
    }

    public function test_parse_response_extracts_json_from_markdown_fence(): void
    {
        $service = app(FormImageOcrService::class);

        $parsed = $service->parseResponse("```json\n{\"company\":\"Tittu\"}\n```");

        $this->assertSame('Tittu', $parsed['company']);
    }
}
