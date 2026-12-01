<?php

namespace Tests\Unit\Chatbot;

use App\Domains\Chatbot\Services\FlowDataNormalizer;
use App\Models\ChatbotFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class FlowDataNormalizerTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private FlowDataNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        $this->normalizer = app(FlowDataNormalizer::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownTenant();
        parent::tearDown();
    }

    public function test_normalizes_reactflow_format(): void
    {
        $flow = ChatbotFlow::factory()->create([
            'exported_data' => [
                'nodes' => [
                    ['id' => 'n1', 'type' => 'welcomeMessage', 'data' => ['message' => 'Hello']],
                    ['id' => 'n2', 'type' => 'delay', 'data' => ['delay_seconds' => 5]],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'n1', 'target' => 'n2', 'sourceHandle' => 'output_1'],
                ],
            ],
        ]);

        $result = $this->normalizer->normalize($flow);

        $this->assertArrayHasKey('n1', $result);
        $this->assertArrayHasKey('n2', $result);
        $this->assertSame('welcomeMessage', $result['n1']['class']);
        $this->assertSame('Hello', $result['n1']['data']['message']);
    }

    public function test_normalizes_drawflow_format(): void
    {
        $flow = ChatbotFlow::factory()->create([
            'exported_data' => [
                'drawflow' => [
                    'Home' => [
                        'data' => [
                            'node_1' => [
                                'id' => 1,
                                'class' => 'welcomeMessage',
                                'data' => ['message' => 'Hi there'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $result = $this->normalizer->normalize($flow);

        $this->assertNotEmpty($result);
    }

    public function test_returns_empty_for_null_data(): void
    {
        $flow = ChatbotFlow::factory()->create(['exported_data' => null]);

        $result = $this->normalizer->normalize($flow);

        $this->assertEmpty($result);
    }

    public function test_indexes_edges_by_source(): void
    {
        $flow = ChatbotFlow::factory()->create([
            'exported_data' => [
                'nodes' => [
                    ['id' => 'n1', 'type' => 'welcomeMessage', 'data' => []],
                    ['id' => 'n2', 'type' => 'delay', 'data' => []],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'n1', 'target' => 'n2', 'sourceHandle' => 'output_1'],
                ],
            ],
        ]);

        $result = $this->normalizer->normalize($flow);

        $this->assertArrayHasKey('outputs', $result['n1']);
    }

    public function test_null_source_handles_become_ordered_outputs(): void
    {
        $flow = ChatbotFlow::factory()->create([
            'exported_data' => [
                'nodes' => [
                    ['id' => 'bh', 'type' => 'dateTimeCondition', 'data' => []],
                    ['id' => 'open', 'type' => 'welcomeMessage', 'data' => []],
                    ['id' => 'closed', 'type' => 'welcomeMessage', 'data' => []],
                ],
                'edges' => [
                    ['source' => 'bh', 'target' => 'open', 'sourceHandle' => null],
                    ['source' => 'bh', 'target' => 'closed', 'sourceHandle' => ''],
                ],
            ],
        ]);

        $result = $this->normalizer->normalize($flow);

        $this->assertSame('open', $result['bh']['outputs']['open']['connections'][0]['node']);
        $this->assertSame('closed', $result['bh']['outputs']['closed']['connections'][0]['node']);
    }

    public function test_default_source_handles_on_business_hours_become_open_closed(): void
    {
        $flow = ChatbotFlow::factory()->create([
            'exported_data' => [
                'nodes' => [
                    ['id' => 'bh', 'type' => 'dateTimeCondition', 'data' => []],
                    ['id' => 'open', 'type' => 'welcomeMessage', 'data' => []],
                    ['id' => 'closed', 'type' => 'welcomeMessage', 'data' => []],
                ],
                'edges' => [
                    ['source' => 'bh', 'target' => 'open', 'sourceHandle' => 'default'],
                    ['source' => 'bh', 'target' => 'closed', 'sourceHandle' => 'default'],
                ],
            ],
        ]);

        $result = $this->normalizer->normalize($flow);

        $this->assertSame('open', $result['bh']['outputs']['open']['connections'][0]['node']);
        $this->assertSame('closed', $result['bh']['outputs']['closed']['connections'][0]['node']);
    }

    public function test_branch_handles_keep_fan_out_targets_in_edge_order(): void
    {
        $flow = ChatbotFlow::factory()->create([
            'exported_data' => [
                'nodes' => [
                    ['id' => 'welcome', 'type' => 'welcomeMessage', 'data' => ['quickReplies' => []]],
                    ['id' => 'old_next', 'type' => 'welcomeMessage', 'data' => []],
                    ['id' => 'yes_branch', 'type' => 'welcomeMessage', 'data' => []],
                    ['id' => 'no_branch', 'type' => 'welcomeMessage', 'data' => []],
                ],
                'edges' => [
                    ['id' => 'e_old_yes', 'source' => 'welcome', 'target' => 'old_next', 'sourceHandle' => 'reply-0'],
                    ['id' => 'e_new_yes', 'source' => 'welcome', 'target' => 'yes_branch', 'sourceHandle' => 'reply-0'],
                    ['id' => 'e_dup_yes', 'source' => 'welcome', 'target' => 'yes_branch', 'sourceHandle' => 'reply-0'],
                    ['id' => 'e_old_no', 'source' => 'welcome', 'target' => 'old_next', 'sourceHandle' => 'reply-1'],
                    ['id' => 'e_new_no', 'source' => 'welcome', 'target' => 'no_branch', 'sourceHandle' => 'reply-1'],
                ],
            ],
        ]);

        $result = $this->normalizer->normalize($flow, bypassCache: true);

        $this->assertSame(
            [['node' => 'old_next'], ['node' => 'yes_branch']],
            $result['welcome']['outputs']['reply-0']['connections']
        );
        $this->assertSame(
            [['node' => 'old_next'], ['node' => 'no_branch']],
            $result['welcome']['outputs']['reply-1']['connections']
        );
    }

    public function test_normalize_does_not_return_stale_cache_after_trigger_change(): void
    {
        $flow = ChatbotFlow::factory()->create([
            'exported_data' => [
                'nodes' => [
                    [
                        'id' => 'welcome_1',
                        'type' => 'welcomeMessage',
                        'data' => [
                            'triggerKeyword' => 'devchatbot',
                            'welcomeMessage' => 'Old',
                        ],
                    ],
                ],
                'edges' => [],
            ],
        ]);

        $first = $this->normalizer->normalize($flow);
        $this->assertSame('devchatbot', $first['welcome_1']['data']['triggerKeyword']);

        // Simulate a stale legacy cache entry that would previously keep serving
        // the old keyword even after Save Flow wrote a new trigger.
        $cache = app(\App\Domains\Chatbot\Support\FlowCacheManager::class);
        $cache->putNodeMap($flow->id, [
            'welcome_1' => [
                'id' => 'welcome_1',
                'class' => 'welcomeMessage',
                'data' => ['triggerKeyword' => 'devchatbot'],
                'outputs' => ['output_1' => ['connections' => []]],
            ],
        ], '');

        $flow->update([
            'exported_data' => [
                'nodes' => [
                    [
                        'id' => 'welcome_1',
                        'type' => 'welcomeMessage',
                        'data' => [
                            'triggerKeyword' => 'testing',
                            'welcomeMessage' => 'New',
                        ],
                    ],
                ],
                'edges' => [],
            ],
        ]);

        $fresh = $flow->refresh();
        $this->normalizer->refreshCache($fresh);

        $second = $this->normalizer->normalize($fresh);
        $this->assertSame('testing', $second['welcome_1']['data']['triggerKeyword']);
    }
}
