<?php

namespace Tests\Feature\Webhooks;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookSubscriptionStatus;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class WebhookSubscriptionTest extends TestCase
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
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_index_page_shows_subscriptions(): void
    {
        tenancy()->initialize($this->testTenant);

        WebhookSubscription::factory()->count(3)->create();

        $this->actingAsTenantUser()
            ->get(route('webhooks.index'))
            ->assertOk()
            ->assertViewIs('webhooks.index')
            ->assertViewHas('subscriptions')
            ->assertViewHas('mailLists');
    }

    public function test_store_creates_subscription_with_secret_key(): void
    {
        tenancy()->initialize($this->testTenant);

        $this->actingAsTenantUser()
            ->post(route('webhooks.store'), [
                'url' => 'https://example.com/webhook',
                'description' => 'CRM Integration',
                'events' => ['new_lead'],
                'status' => 'active',
            ])
            ->assertRedirect(route('webhooks.index'));

        $sub = WebhookSubscription::query()->first();
        $this->assertNotNull($sub);
        $this->assertSame('https://example.com/webhook', $sub->url);
        $this->assertSame('CRM Integration', $sub->description);
        $this->assertSame(WebhookSubscriptionStatus::Active, $sub->status);
        $this->assertNotEmpty($sub->secret_key);
        $this->assertSame(32, strlen($sub->secret_key));
        $this->assertSame($this->testLine->id, $sub->whatsapp_line_id);
    }

    public function test_store_binds_webhook_to_selected_phone_number(): void
    {
        tenancy()->initialize($this->testTenant);

        $secondary = \App\Models\WhatsappLine::factory()->create([
            'phone' => '919988776655',
            'display_name' => 'Secondary Line',
            'is_default' => false,
        ]);

        $this->actingAsTenantUser()
            ->post(route('webhooks.store'), [
                'url' => 'https://example.com/secondary-hook',
                'description' => 'Secondary CRM',
                'whatsapp_line_id' => $secondary->id,
                'events' => ['new_lead'],
                'status' => 'active',
            ])
            ->assertRedirect(route('webhooks.index'));

        $sub = WebhookSubscription::query()->where('url', 'https://example.com/secondary-hook')->first();
        $this->assertNotNull($sub);
        $this->assertSame($secondary->id, $sub->whatsapp_line_id);
    }

    public function test_store_allows_multiple_webhooks_on_same_phone_number(): void
    {
        tenancy()->initialize($this->testTenant);

        $payload = [
            'whatsapp_line_id' => $this->testLine->id,
            'events' => ['new_lead'],
            'status' => 'active',
        ];

        $this->actingAsTenantUser()
            ->post(route('webhooks.store'), $payload + [
                'url' => 'https://example.com/hook-a',
                'description' => 'Hook A',
            ])
            ->assertRedirect(route('webhooks.index'));

        $this->actingAsTenantUser()
            ->post(route('webhooks.store'), $payload + [
                'url' => 'https://example.com/hook-b',
                'description' => 'Hook B',
            ])
            ->assertRedirect(route('webhooks.index'));

        $this->assertSame(2, WebhookSubscription::query()
            ->where('whatsapp_line_id', $this->testLine->id)
            ->count());
    }

    public function test_index_page_exposes_phone_line_options(): void
    {
        tenancy()->initialize($this->testTenant);

        $this->actingAsTenantUser()
            ->get(route('webhooks.index'))
            ->assertOk()
            ->assertViewHas('lines')
            ->assertSee('name="whatsapp_line_id"', false);
    }

    public function test_store_validates_url_format(): void
    {
        tenancy()->initialize($this->testTenant);

        $this->actingAsTenantUser()
            ->post(route('webhooks.store'), [
                'url' => 'not-a-valid-url',
                'description' => 'Test',
                'events' => ['new_lead'],
                'status' => 'active',
            ])
            ->assertSessionHasErrors('url');
    }

    public function test_store_validates_required_fields(): void
    {
        tenancy()->initialize($this->testTenant);

        $this->actingAsTenantUser()
            ->post(route('webhooks.store'), [])
            ->assertSessionHasErrors(['url', 'description', 'events', 'status']);
    }

    public function test_update_modifies_subscription(): void
    {
        tenancy()->initialize($this->testTenant);

        $sub = WebhookSubscription::factory()->create();

        $this->actingAsTenantUser()
            ->put(route('webhooks.update', $sub), [
                'url' => 'https://new-url.com/hook',
                'description' => 'Updated Description',
                'events' => ['new_lead'],
                'status' => 'inactive',
            ])
            ->assertRedirect(route('webhooks.index'));

        $sub->refresh();
        $this->assertSame('https://new-url.com/hook', $sub->url);
        $this->assertSame('Updated Description', $sub->description);
        $this->assertSame(WebhookSubscriptionStatus::Inactive, $sub->status);
    }

    public function test_destroy_deletes_subscription_and_deliveries(): void
    {
        tenancy()->initialize($this->testTenant);

        $sub = WebhookSubscription::factory()->create();
        WebhookDelivery::factory()->count(3)->forSubscription($sub)->create();

        $this->assertSame(3, WebhookDelivery::query()->count());

        $this->actingAsTenantUser()
            ->delete(route('webhooks.destroy', $sub))
            ->assertRedirect(route('webhooks.index'));

        // Soft delete - force delete check
        $this->assertSoftDeleted('webhook_subscriptions', ['id' => $sub->id]);
    }

    public function test_toggle_status_flips_active_inactive(): void
    {
        tenancy()->initialize($this->testTenant);

        $sub = WebhookSubscription::factory()->active()->create();
        $this->assertSame(WebhookSubscriptionStatus::Active, $sub->status);

        $response = $this->actingAsTenantUser()
            ->post(route('webhooks.toggle', $sub))
            ->assertOk()
            ->assertJson(['status' => 'inactive', 'label' => 'Inactive']);

        $sub->refresh();
        $this->assertSame(WebhookSubscriptionStatus::Inactive, $sub->status);

        // Toggle back
        $this->actingAsTenantUser()
            ->post(route('webhooks.toggle', $sub))
            ->assertOk()
            ->assertJson(['status' => 'active', 'label' => 'Active']);

        $sub->refresh();
        $this->assertSame(WebhookSubscriptionStatus::Active, $sub->status);
    }

    public function test_regenerate_secret_generates_new_key(): void
    {
        tenancy()->initialize($this->testTenant);

        $sub = WebhookSubscription::factory()->create();
        $oldKey = $sub->secret_key;

        $response = $this->actingAsTenantUser()
            ->post(route('webhooks.regenerate-secret', $sub))
            ->assertOk()
            ->assertJsonStructure(['secret_key']);

        $sub->refresh();
        $this->assertNotSame($oldKey, $sub->secret_key);
        $this->assertSame(32, strlen($sub->secret_key));
    }

    public function test_test_delivery_sends_sample_payload(): void
    {
        tenancy()->initialize($this->testTenant);

        Http::fake(['*' => Http::response(['success' => true], 200)]);

        $sub = WebhookSubscription::factory()->active()->create([
            'whatsapp_line_id' => $this->testLine->id,
        ]);

        $response = $this->actingAsTenantUser()
            ->post(route('webhooks.test', $sub))
            ->assertOk()
            ->assertJsonStructure(['status', 'response_status', 'duration_ms']);

        $delivery = WebhookDelivery::query()->first();
        $this->assertNotNull($delivery);
        $this->assertSame(WebhookDeliveryStatus::Sent, $delivery->status);
        $this->assertSame(200, $delivery->response_status);
    }

    public function test_test_delivery_uses_custom_lead_phone_and_subscription_business_line(): void
    {
        tenancy()->initialize($this->testTenant);

        Http::fake(['*' => Http::response(['success' => true], 200)]);

        $businessLine = \App\Models\WhatsappLine::factory()->create([
            'phone' => '917618720475',
            'display_name' => 'Lead Gen Line',
            'is_default' => false,
        ]);

        $sub = WebhookSubscription::factory()->active()->create([
            'whatsapp_line_id' => $businessLine->id,
        ]);

        $this->actingAsTenantUser()
            ->postJson(route('webhooks.test', $sub), [
                'lead_phone' => '1122334456',
            ])
            ->assertOk()
            ->assertJson(['status' => 'sent']);

        $delivery = WebhookDelivery::query()->first();
        $this->assertNotNull($delivery);
        $this->assertSame('1122334456', data_get($delivery->payload, 'data.phone'));
        $this->assertSame('911122334456', data_get($delivery->payload, 'data.phone_e164'));
        $this->assertSame('7618720475', data_get($delivery->payload, 'data.business_phone'));
        $this->assertSame('917618720475', data_get($delivery->payload, 'data.to'));
    }

    public function test_test_url_uses_selected_line_and_custom_lead_phone(): void
    {
        tenancy()->initialize($this->testTenant);

        Http::fake(['*' => Http::response(['success' => true], 200)]);

        $businessLine = \App\Models\WhatsappLine::factory()->create([
            'phone' => '917618720475',
            'display_name' => 'Lead Gen Line',
            'is_default' => false,
        ]);

        $this->actingAsTenantUser()
            ->postJson(route('webhooks.test-url'), [
                'url' => 'https://example.com/crm-hook',
                'whatsapp_line_id' => $businessLine->id,
                'lead_phone' => '1122334456',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        Http::assertSent(function ($request) {
            $data = $request->data();

            return $request->url() === 'https://example.com/crm-hook'
                && data_get($data, 'data.phone') === '1122334456'
                && data_get($data, 'data.business_phone') === '7618720475'
                && data_get($data, 'data.to') === '917618720475';
        });
    }

    public function test_test_delivery_records_failure_on_error(): void
    {
        tenancy()->initialize($this->testTenant);

        Http::fake(['*' => Http::response('Server Error', 500)]);

        $sub = WebhookSubscription::factory()->active()->create();

        $this->actingAsTenantUser()
            ->post(route('webhooks.test', $sub))
            ->assertOk()
            ->assertJson(['status' => 'failed']);

        $delivery = WebhookDelivery::query()->first();
        $this->assertSame(WebhookDeliveryStatus::Failed, $delivery->status);
        $this->assertSame(500, $delivery->response_status);
    }
}
