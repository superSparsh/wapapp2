<?php

declare(strict_types=1);

namespace Tests\Unit\Inbox;

use App\Domains\Inbox\Services\InboxMediaService;
use App\Domains\Inbox\Support\InboxPresenter;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class InboxMediaServiceTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private InboxMediaService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        Storage::fake((string) config('whatsapp.media.disk', 'public'));
        $this->service = app(InboxMediaService::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_store_from_remote_url_writes_inbound_path(): void
    {
        Http::fake([
            'https://cdn.example.com/*' => Http::response('fake-image-bytes', 200, [
                'Content-Type' => 'image/jpeg',
            ]),
        ]);

        $stored = $this->service->storeFromRemoteUrl(
            'https://cdn.example.com/photo.jpg',
            'customer.jpg',
            'image/jpeg',
        );

        $this->assertStringStartsWith('inbox/inbound/', $stored['path']);
        $this->assertStringContainsString('/inbox/media/', $stored['url']);
        Storage::disk((string) config('whatsapp.media.disk', 'public'))->assertExists($stored['path']);
    }

    public function test_persist_inbound_message_media_sets_local_path_and_display_url(): void
    {
        Http::fake([
            'https://cdn.example.com/*' => Http::response('inbound-bytes', 200, [
                'Content-Type' => 'image/png',
            ]),
        ]);

        $conversation = Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
        ]);

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'body' => 'photo',
            'direction' => MessageDirection::Inbound,
            'message_type' => MessageType::Image,
            'status' => \App\Enums\MessageStatus::Delivered,
            'metadata' => [
                'media_url' => 'https://cdn.example.com/inbound.png',
                'file_name' => 'inbound.png',
            ],
        ]);

        $this->assertTrue($this->service->persistInboundMessageMedia($message));

        $message->refresh();
        $metadata = $message->metadata;

        $this->assertSame('https://cdn.example.com/inbound.png', $metadata['media_url_remote'] ?? null);
        $this->assertStringStartsWith('inbox/inbound/', (string) ($metadata['media_path'] ?? ''));
        $this->assertStringContainsString('/inbox/media/', (string) ($metadata['media_url_local'] ?? ''));

        $display = InboxPresenter::displayMediaUrl($metadata);
        $this->assertNotNull($display);
        $this->assertStringContainsString('/inbox/media/inbox/inbound/', $display);
        $this->assertStringNotContainsString('cdn.example.com', $display);
    }

    public function test_display_url_prefers_inbound_media_path(): void
    {
        $url = InboxPresenter::displayMediaUrl([
            'media_url' => 'https://cdn.example.com/remote.jpg',
            'media_path' => 'inbox/inbound/abc.jpg',
        ]);

        $this->assertNotNull($url);
        $this->assertStringContainsString('/inbox/media/inbox/inbound/abc.jpg', $url);
    }

    public function test_display_url_ignores_bare_remote_cdn_links(): void
    {
        $url = InboxPresenter::displayMediaUrl([
            'media_url' => 'https://cdn.example.com/voice.ogg',
        ]);

        $this->assertNull($url);
    }

    public function test_persist_inbound_audio_stores_lifetime_local_copy(): void
    {
        Http::fake([
            'https://cdn.example.com/*' => Http::response('ogg-bytes', 200, [
                'Content-Type' => 'audio/ogg',
            ]),
        ]);

        $conversation = Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
        ]);

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'body' => '[AUDIO message]',
            'direction' => MessageDirection::Inbound,
            'message_type' => MessageType::Audio,
            'status' => \App\Enums\MessageStatus::Delivered,
            'metadata' => [
                'media_url' => 'https://cdn.example.com/voice.ogg',
                'file_name' => 'voice.ogg',
                'file_type' => 'audio/ogg; codecs=opus',
                'raw_message' => [
                    'url' => 'https://cdn.example.com/voice.ogg',
                    'filename' => 'voice.ogg',
                    'mimeType' => 'audio/ogg; codecs=opus',
                ],
            ],
        ]);

        $this->assertTrue($this->service->persistInboundMessageMedia($message));
        $message->refresh();

        $path = (string) ($message->metadata['media_path'] ?? '');
        $this->assertStringStartsWith('inbox/inbound/', $path);
        Storage::disk((string) config('whatsapp.media.disk', 'public'))->assertExists($path);

        $display = InboxPresenter::displayMediaUrl($message->metadata);
        $this->assertNotNull($display);
        $this->assertStringContainsString('/inbox/media/inbox/inbound/', $display);

        $this->assertTrue(method_exists($this->service, 'stream'));
        $response = $this->service->stream($path);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('audio/ogg', (string) $response->headers->get('Content-Type'));
    }

    public function test_persist_marks_http_403_as_permanent_and_stops_retrying(): void
    {
        Http::fake([
            'https://cdn.example.com/*' => Http::response('Forbidden', 403),
        ]);

        $conversation = Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
        ]);

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'body' => 'photo',
            'direction' => MessageDirection::Inbound,
            'message_type' => MessageType::Image,
            'status' => \App\Enums\MessageStatus::Delivered,
            'metadata' => [
                'media_url' => 'https://cdn.example.com/expired.jpg',
            ],
        ]);

        $this->assertFalse($this->service->persistInboundMessageMedia($message));

        $message->refresh();
        $metadata = $message->metadata;
        $this->assertTrue((bool) ($metadata['media_persist_failed'] ?? false));
        $this->assertSame(403, (int) ($metadata['media_persist_failed_status'] ?? 0));
        $this->assertSame('https://cdn.example.com/expired.jpg', $metadata['media_persist_failed_url'] ?? null);

        Http::assertSentCount(1);

        // Second pass must not hit the CDN again.
        $this->assertFalse($this->service->persistInboundMessageMedia($message->fresh()));
        Http::assertSentCount(1);
        $this->assertTrue($this->service->hasPermanentPersistFailure($message->fresh()->metadata ?? []));
    }
}
