<?php

namespace Tests\Unit\Inbox;

use App\Domains\Inbox\Services\InboxMessageService;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class InboxConversationWritesTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private InboxMessageService $messageService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        $this->messageService = app(InboxMessageService::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_inbound_increments_unread_atomically_and_skips_duplicate_external_id(): void
    {
        $contact = Contact::factory()->create(['phone' => '918888888811']);
        $conversation = Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'contact_id' => $contact->id,
            'contact_phone' => $contact->phone,
            'line_phone' => $this->testLine->phone,
            'contact_name' => $contact->name,
            'unread_count' => 0,
            'last_message_at' => now()->subMinute(),
        ]);

        $this->messageService->recordInbound($conversation, 'First', 'wamid.LOCK-1');
        $this->messageService->recordInbound($conversation->fresh(), 'Second', 'wamid.LOCK-2');
        $duplicate = $this->messageService->recordInbound($conversation->fresh(), 'First again', 'wamid.LOCK-1');

        $this->assertSame(2, $conversation->fresh()->unread_count);
        $this->assertSame('First', $duplicate->body);
        $this->assertSame(2, Message::query()->where('conversation_id', $conversation->id)->count());

        $this->messageService->markRead($conversation->fresh());
        $this->assertSame(0, $conversation->fresh()->unread_count);

        $this->messageService->recordInbound($conversation->fresh(), 'Third', 'wamid.LOCK-3');
        $this->assertSame(1, $conversation->fresh()->unread_count);

        $this->assertSame(1, $this->messageService->markAllReadByIds([$conversation->id]));
        $this->assertSame(0, $conversation->fresh()->unread_count);
    }
}
