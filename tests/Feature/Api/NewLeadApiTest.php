<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Enums\TenantUserAccountType;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TenantUserAccess;
use App\Models\WhatsappLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class NewLeadApiTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private string $apiToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();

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

    public function test_leads_require_api_token(): void
    {
        $this->getJson('/api/v1/leads')->assertUnauthorized();
    }

    public function test_lists_first_inbound_message_and_filters_by_date_range(): void
    {
        WhatsappLine::withoutEvents(function (): void {
            $this->testLine->forceFill([
                'phone' => '916362879913',
                'display_name' => 'Lead Line',
            ])->save();
        });

        $inside = $this->leadConversation(
            name: 'shivasuni125',
            phone: '919876543210',
            body: 'https://www.meta.ai/share/m/ZPoXMTXCpJ?utm_source=android_meta_ai_sl&open_in_meta_ai=true',
            at: Carbon::parse('2026-12-10 11:15:00', config('app.timezone')),
        );

        Message::query()->create([
            'conversation_id' => $inside->id,
            'body' => 'Later reply from the same lead',
            'direction' => MessageDirection::Inbound,
            'message_type' => MessageType::Text,
            'status' => MessageStatus::Delivered,
        ])->forceFill([
            'created_at' => Carbon::parse('2026-12-11 09:00:00', config('app.timezone')),
        ])->save();

        $this->leadConversation(
            name: 'Older Lead',
            phone: '919811111111',
            body: 'Hello from November',
            at: Carbon::parse('2026-11-02 08:00:00', config('app.timezone')),
        );

        $outboundOnly = Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'contact_id' => Contact::factory()->create(['name' => 'Outbound Only', 'phone' => '919822222222'])->id,
            'contact_phone' => '919822222222',
            'line_phone' => $this->testLine->phone,
            'contact_name' => 'Outbound Only',
        ]);

        Message::query()->create([
            'conversation_id' => $outboundOnly->id,
            'body' => 'Campaign message',
            'direction' => MessageDirection::Outbound,
            'message_type' => MessageType::Template,
            'status' => MessageStatus::Sent,
        ]);

        $response = $this->getJson('/api/v1/leads?'.http_build_query([
            'api_token' => $this->apiToken,
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-15',
        ]));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'shivasuni125')
            ->assertJsonPath('data.0.phone', '9876543210')
            ->assertJsonPath('data.0.business_phone', '6362879913')
            ->assertJsonPath('data.0.message', 'https://www.meta.ai/share/m/ZPoXMTXCpJ?utm_source=android_meta_ai_sl&open_in_meta_ai=true')
            ->assertJsonPath('data.0.phone_e164', '919876543210')
            ->assertJsonPath('data.0.business_line_name', 'Lead Line');

        $this->assertNotEmpty($response->json('data.0.created_at'));
        $this->assertSame($inside->id, $response->json('data.0.conversation_id'));
    }

    public function test_later_inbound_message_is_not_returned_as_a_new_lead(): void
    {
        $conversation = $this->leadConversation(
            name: 'Repeat Contact',
            phone: '919833333333',
            body: 'First message',
            at: Carbon::parse('2026-12-02 10:00:00', config('app.timezone')),
        );

        Message::query()->create([
            'conversation_id' => $conversation->id,
            'body' => 'Second message',
            'direction' => MessageDirection::Inbound,
            'message_type' => MessageType::Text,
            'status' => MessageStatus::Delivered,
        ]);

        $this->getJson('/api/v1/new-leads?'.http_build_query([
            'api_token' => $this->apiToken,
            'search' => 'Second message',
        ]))
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->getJson('/api/v1/leads?'.http_build_query([
            'api_token' => $this->apiToken,
            'phone' => '9833333333',
            'business_phone' => '9999999999',
        ]))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.message', 'First message');
    }

    public function test_rejects_inverted_date_range(): void
    {
        $this->getJson('/api/v1/leads?'.http_build_query([
            'api_token' => $this->apiToken,
            'from_date' => '2026-12-15',
            'to_date' => '2026-12-01',
        ]))->assertUnprocessable();
    }

    public function test_other_business_line_can_be_filtered(): void
    {
        $otherLine = WhatsappLine::query()->create([
            'phone' => '918888888888',
            'display_name' => 'Other Line',
            'status' => $this->testLine->status,
            'is_default' => false,
        ]);

        $this->leadConversation(
            name: 'Default Line Lead',
            phone: '919844444444',
            body: 'On default line',
            at: Carbon::parse('2026-12-08 12:00:00', config('app.timezone')),
        );

        $contact = Contact::factory()->create([
            'name' => 'Other Line Lead',
            'phone' => '919855555555',
        ]);

        $conversation = Conversation::factory()->create([
            'whatsapp_line_id' => $otherLine->id,
            'contact_id' => $contact->id,
            'contact_phone' => $contact->phone,
            'line_phone' => $otherLine->phone,
            'contact_name' => $contact->name,
        ]);

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'body' => 'On other line',
            'direction' => MessageDirection::Inbound,
            'message_type' => MessageType::Text,
            'status' => MessageStatus::Delivered,
        ]);
        $message->forceFill([
            'created_at' => Carbon::parse('2026-12-08 13:00:00', config('app.timezone')),
        ])->save();

        $this->getJson('/api/v1/leads?'.http_build_query([
            'api_token' => $this->apiToken,
            'from_date' => '2026-12-08',
            'to_date' => '2026-12-08',
            'business_phone' => '8888888888',
        ]))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'Other Line Lead')
            ->assertJsonPath('data.0.business_phone', '8888888888');
    }

    private function leadConversation(string $name, string $phone, string $body, Carbon $at): Conversation
    {
        $contact = Contact::factory()->create([
            'name' => $name,
            'phone' => $phone,
        ]);

        $conversation = Conversation::factory()->create([
            'whatsapp_line_id' => $this->testLine->id,
            'contact_id' => $contact->id,
            'contact_phone' => $phone,
            'line_phone' => $this->testLine->phone,
            'contact_name' => $name,
        ]);

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'body' => $body,
            'direction' => MessageDirection::Inbound,
            'message_type' => MessageType::Text,
            'status' => MessageStatus::Delivered,
            'external_message_id' => 'lead_'.Str::random(8),
        ]);

        $message->forceFill([
            'created_at' => $at,
            'updated_at' => $at,
        ])->save();

        return $conversation;
    }
}
