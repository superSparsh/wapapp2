<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Enums\TenantUserAccountType;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CountryPricing;
use App\Models\Message;
use App\Models\PlatformSetting;
use App\Models\Template;
use App\Models\TenantUserAccess;
use App\Models\WalletAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class PartnerInboxApiTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private string $apiToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();

        config([
            'whatsapp.outbound_driver' => 'local',
            'whatsapp.alibaba.access_key_id' => null,
            'whatsapp.alibaba.access_key_secret' => null,
            'billing.service_free_messages_per_month' => 0,
            'inbox.wallet_min_balance' => 0,
        ]);

        PlatformSetting::query()->updateOrCreate(
            ['key' => 'wallet.conversion_price'],
            ['value' => '100'],
        );

        CountryPricing::query()->create([
            'country_code' => 'IN',
            'country_name' => 'India',
            'currency' => 'USD',
            'marketing_price' => 0.01,
            'utility_price' => 0.005,
            'status' => 1,
        ]);

        WalletAccount::query()->firstOrCreate([], [
            'balance' => 500,
            'currency' => 'INR',
        ]);

        $this->apiToken = Str::random(60);
        $this->testUser->forceFill(['api_token' => $this->apiToken])->save();

        tenancy()->central(function (): void {
            TenantUserAccess::query()->create([
                'email' => strtolower((string) $this->testUser->email),
                'phone' => $this->testUser->phone,
                'tenant_id' => $this->testTenant->id,
                'account_type' => TenantUserAccountType::Owner,
                'is_active' => true,
                'api_token' => $this->apiToken,
            ]);
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_inbox_endpoints_require_api_token(): void
    {
        $this->getJson('/api/v1/inbox/phones')->assertUnauthorized();
        $this->getJson('/api/v1/inbox/conversations?whatsapp_number=919999999999')->assertUnauthorized();
        $this->postJson('/api/v1/inbox/send-message', [
            'whatsapp_number' => '919999999999',
            'to' => '919876543210',
            'message' => 'Hello',
        ])->assertUnauthorized();
    }

    public function test_phones_lists_connected_numbers(): void
    {
        $this->getJson('/api/v1/inbox/phones?api_token='.$this->apiToken)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.phone', '919999999999');
    }

    public function test_conversations_and_messages_are_number_locked(): void
    {
        $contact = Contact::factory()->create(['name' => 'GMN Site', 'phone' => '918888888801']);
        $conversation = Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'contact_id' => $contact->id,
            'contact_phone' => $contact->phone,
            'line_phone' => $this->testLine->phone,
            'contact_name' => $contact->name,
            'last_message_at' => now(),
            'unread_count' => 1,
        ]);

        Message::query()->create([
            'conversation_id' => $conversation->id,
            'body' => 'Good',
            'direction' => MessageDirection::Inbound,
            'message_type' => MessageType::Interactive,
            'status' => MessageStatus::Delivered,
            'metadata' => [
                'interactive_reply_type' => 'button_reply',
                'interactive_reply_id' => 'good',
                'interactive' => [
                    'button_reply' => ['id' => 'good', 'title' => 'Good'],
                ],
            ],
        ]);

        $this->getJson('/api/v1/inbox/conversations?'.http_build_query([
            'api_token' => $this->apiToken,
            'whatsapp_number' => $this->testLine->phone,
        ]))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.whatsapp_number', '919999999999')
            ->assertJsonPath('data.conversations.0.contact_phone', '918888888801');

        $this->getJson('/api/v1/inbox/conversations?'.http_build_query([
            'api_token' => $this->apiToken,
            'whatsapp_number' => '911111111111',
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['whatsapp_number']);

        $messages = $this->getJson('/api/v1/inbox/messages?'.http_build_query([
            'api_token' => $this->apiToken,
            'whatsapp_number' => $this->testLine->phone,
            'to' => $contact->phone,
        ]))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.messages.0.body', 'Good')
            ->assertJsonPath('data.messages.0.is_interactive_reply', true)
            ->assertJsonPath('data.messages.0.interactive_reply_id', 'good');

        $this->assertTrue((bool) data_get($messages->json(), 'data.window.within_window'));
    }

    public function test_send_message_uses_service_wallet_metadata_and_sends(): void
    {
        $contact = Contact::factory()->create(['phone' => '918888888802']);
        $conversation = Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'contact_id' => $contact->id,
            'contact_phone' => $contact->phone,
            'line_phone' => $this->testLine->phone,
            'contact_name' => 'Buyer',
            'last_message_at' => now(),
        ]);

        // Open 24h window with a recent inbound.
        Message::query()->create([
            'conversation_id' => $conversation->id,
            'body' => 'Hi',
            'direction' => MessageDirection::Inbound,
            'message_type' => MessageType::Text,
            'status' => MessageStatus::Delivered,
            'created_at' => now()->subMinutes(5),
        ]);

        $response = $this->postJson('/api/v1/inbox/send-message', [
            'api_token' => $this->apiToken,
            'whatsapp_number' => $this->testLine->phone,
            'to' => $contact->phone,
            'message' => 'Thanks for your feedback.',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'sent');

        $messageId = (string) $response->json('message_id');
        $message = Message::query()->where('uuid', $messageId)->first();

        $this->assertNotNull($message);
        $this->assertSame(MessageStatus::Sent, $message->status);
        $this->assertSame(MessageDirection::Outbound, $message->direction);
        $this->assertTrue((bool) data_get($message->metadata, 'billable'));
        $this->assertSame('inbox', data_get($message->metadata, 'wallet_source'));
        $this->assertSame('SERVICE', data_get($message->metadata, 'pricing_category'));
    }

    public function test_send_message_rejects_outside_service_window(): void
    {
        $contact = Contact::factory()->create(['phone' => '918888888803']);
        Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'contact_id' => $contact->id,
            'contact_phone' => $contact->phone,
            'line_phone' => $this->testLine->phone,
            'last_message_at' => now()->subDays(3),
        ]);

        $this->postJson('/api/v1/inbox/send-message', [
            'api_token' => $this->apiToken,
            'whatsapp_number' => $this->testLine->phone,
            'to' => $contact->phone,
            'message' => 'Too late',
        ])->assertStatus(422);
    }

    public function test_send_template_requires_from_number_and_sends(): void
    {
        $template = Template::factory()->create([
            'code' => '1125253687146348601',
            'category' => 'UTILITY',
        ]);

        $this->postJson('/api/v1/inbox/send-template', [
            'api_token' => $this->apiToken,
            'template_uid' => $template->uuid,
            'to' => '919876543299',
        ])->assertStatus(422);

        $this->postJson('/api/v1/inbox/send-template', [
            'api_token' => $this->apiToken,
            'whatsapp_number' => $this->testLine->phone,
            'template_uid' => $template->uuid,
            'to' => '919876543299',
            'variable_name' => [
                'time_of_day' => 'afternoon',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'sent')
            ->assertJsonPath('from', '919999999999');
    }

    public function test_send_media_inside_window(): void
    {
        $contact = Contact::factory()->create(['phone' => '918888888804']);
        $conversation = Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'contact_id' => $contact->id,
            'contact_phone' => $contact->phone,
            'line_phone' => $this->testLine->phone,
            'last_message_at' => now(),
        ]);

        Message::query()->create([
            'conversation_id' => $conversation->id,
            'body' => 'Share statement',
            'direction' => MessageDirection::Inbound,
            'message_type' => MessageType::Text,
            'status' => MessageStatus::Delivered,
        ]);

        $file = UploadedFile::fake()->create('statement.pdf', 100, 'application/pdf');

        $this->post('/api/v1/inbox/send-media', [
            'api_token' => $this->apiToken,
            'whatsapp_number' => $this->testLine->phone,
            'to' => $contact->phone,
            'media_type' => 'document',
            'caption' => 'Your statement',
            'file' => $file,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'sent');
    }

    public function test_unread_count_and_window_status(): void
    {
        $contact = Contact::factory()->create(['phone' => '918888888805']);
        $conversation = Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'contact_id' => $contact->id,
            'contact_phone' => $contact->phone,
            'line_phone' => $this->testLine->phone,
            'last_message_at' => now(),
            'unread_count' => 2,
        ]);

        Message::query()->create([
            'conversation_id' => $conversation->id,
            'body' => 'Hello',
            'direction' => MessageDirection::Inbound,
            'message_type' => MessageType::Text,
            'status' => MessageStatus::Delivered,
        ]);

        $this->getJson('/api/v1/inbox/unread-count?'.http_build_query([
            'api_token' => $this->apiToken,
            'whatsapp_number' => $this->testLine->phone,
        ]))
            ->assertOk()
            ->assertJsonPath('data.unread_conversations', 1);

        $this->getJson('/api/v1/inbox/window-status?'.http_build_query([
            'api_token' => $this->apiToken,
            'whatsapp_number' => $this->testLine->phone,
            'to' => $contact->phone,
        ]))
            ->assertOk()
            ->assertJsonPath('data.window.within_window', true);
    }
}
