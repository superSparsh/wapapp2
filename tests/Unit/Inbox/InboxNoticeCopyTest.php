<?php

declare(strict_types=1);

namespace Tests\Unit\Inbox;

use App\Domains\Inbox\Support\InboxNoticeCopy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InboxNoticeCopyTest extends TestCase
{
    #[DataProvider('noticeProvider')]
    public function test_maps_technical_labels_to_layman_copy(string $body, ?string $type, string $expectedSnippet): void
    {
        $display = InboxNoticeCopy::display($body, $type);

        $this->assertStringContainsString($expectedSnippet, $display);
        $this->assertNotSame($body, $display);
    }

    public function test_leaves_normal_chat_text_unchanged(): void
    {
        $this->assertSame('Hello, I need help', InboxNoticeCopy::display('Hello, I need help', 'text'));
    }

    public static function noticeProvider(): array
    {
        return [
            'user preferences' => ['User preferences', 'text', 'marketing message preferences'],
            'user preferences bracket' => ['[USER_PREFERENCES message]', null, 'marketing message preferences'],
            'unsupported raw' => ['unsupported', 'text', 'does not share with businesses'],
            'unsupported bracket' => ['[UNSUPPORTED message]', null, 'does not share with businesses'],
            'unknown type' => ['', 'unknown', 'does not share with businesses'],
            'changed number' => ['User changed number', 'system', 'changed their WhatsApp phone number'],
            'request welcome' => ['request_welcome', null, 'opened the chat'],
            'reaction removed' => ['Reaction removed', 'reaction', 'removed their reaction'],
        ];
    }
}
