<?php

namespace Tests\Unit\Chatbot;

use App\Domains\Chatbot\Support\FlowNodeDataMapper;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FlowNodeDataMapperTest extends TestCase
{
    private FlowNodeDataMapper $mapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mapper = new FlowNodeDataMapper;
    }

    #[Test]
    public function it_syncs_welcome_message_fields_for_runtime(): void
    {
        $result = $this->mapper->prepareForStorage([
            'nodes' => [
                [
                    'id' => 'welcome_1',
                    'type' => 'welcomeMessage',
                    'data' => [
                        'label' => 'Welcome',
                        'message' => 'Hello there',
                        'keywords' => 'hi, hello',
                    ],
                ],
            ],
            'edges' => [],
        ]);

        $data = $result['nodes'][0]['data'];

        $this->assertSame('Hello there', $data['text']);
        $this->assertSame('hi, hello', $data['triggerKeyword']);
        $this->assertSame('text', $data['messageType']);
    }

    #[Test]
    public function it_syncs_media_message_file_url_aliases_for_runtime(): void
    {
        $result = $this->mapper->prepareForStorage([
            'nodes' => [
                [
                    'id' => 'media_1',
                    'type' => 'mediaMessage',
                    'data' => [
                        'label' => 'Image',
                        'mediaType' => 'image',
                        'caption' => 'Hello photo',
                        'fileUrl' => '/storage/chatbot/media/demo.jpg',
                        'fileName' => 'demo.jpg',
                    ],
                ],
            ],
            'edges' => [],
        ]);

        $data = $result['nodes'][0]['data'];

        $this->assertSame('chatbot/media/demo.jpg', $data['media_path']);
        $this->assertSame('Hello photo', $data['caption']);
        $this->assertSame('image', $data['media_type']);
        $this->assertStringContainsString('automation/chatbot/media/chatbot/media/demo.jpg', $data['fileUrl']);
        $this->assertSame($data['fileUrl'], $data['mediaUrl']);
    }

    #[Test]
    public function it_converts_interactive_options_into_buttons(): void
    {
        $result = $this->mapper->prepareForStorage([
            'nodes' => [
                [
                    'id' => 'interactive_1',
                    'type' => 'interactiveMessage',
                    'data' => [
                        'label' => 'Menu',
                        'message' => 'Choose one',
                        'interactive_type' => 'button',
                        'options' => ['Yes', 'No'],
                    ],
                ],
            ],
            'edges' => [],
        ]);

        $data = $result['nodes'][0]['data'];

        $this->assertSame('Choose one', $data['bodyText']);
        $this->assertSame('button', $data['interactiveType']);
        $this->assertCount(2, $data['buttons']);
        $this->assertSame('Yes', $data['buttons'][0]['title']);
    }

    #[Test]
    public function it_prepares_editor_data_from_runtime_aliases(): void
    {
        $result = $this->mapper->prepareForEditor([
            'nodes' => [
                [
                    'id' => 'welcome_1',
                    'type' => 'welcomeMessage',
                    'data' => [
                        'text' => 'Runtime text',
                        'triggerKeyword' => 'start',
                    ],
                ],
            ],
            'edges' => [],
        ]);

        $data = $result['nodes'][0]['data'];

        $this->assertSame('Runtime text', $data['message']);
        $this->assertSame('start', $data['keywords']);
    }

    #[Test]
    public function it_keeps_custom_text_separate_from_trigger_on_template_message(): void
    {
        $result = $this->mapper->prepareForStorage([
            'nodes' => [
                [
                    'id' => 'template_1',
                    'type' => 'templateMessage',
                    'data' => [
                        'messageType' => 'custom',
                        'customText' => 'Thanks for writing in.',
                        'triggerKeyword' => 'hello',
                        'keywords' => 'hello',
                        'text' => 'hello',
                    ],
                ],
            ],
            'edges' => [],
        ]);

        $data = $result['nodes'][0]['data'];

        $this->assertSame('custom', $data['messageType']);
        $this->assertSame('Thanks for writing in.', $data['customText']);
        $this->assertSame('Thanks for writing in.', $data['text']);
        $this->assertSame('', $data['triggerKeyword']);
        $this->assertSame('', $data['keywords']);
    }

    #[Test]
    public function it_strips_trigger_keywords_from_template_message_nodes(): void
    {
        $result = $this->mapper->prepareForStorage([
            'nodes' => [
                [
                    'id' => 'template_1',
                    'type' => 'templateMessage',
                    'data' => [
                        'messageType' => 'template',
                        'templateCode' => '1234567890123',
                        'template_name' => 'Promo',
                        'triggerKeyword' => 'promo',
                        'keywords' => 'promo',
                    ],
                ],
            ],
            'edges' => [],
        ]);

        $data = $result['nodes'][0]['data'];

        $this->assertSame('template', $data['messageType']);
        $this->assertSame('', $data['triggerKeyword']);
        $this->assertSame('', $data['keywords']);
    }

    #[Test]
    public function it_keeps_fan_out_edges_and_drops_only_exact_duplicates(): void
    {
        $result = $this->mapper->prepareForStorage([
            'nodes' => [
                ['id' => 'welcome', 'type' => 'welcomeMessage', 'data' => []],
                ['id' => 'msg_a', 'type' => 'welcomeMessage', 'data' => []],
                ['id' => 'msg_b', 'type' => 'welcomeMessage', 'data' => []],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'welcome', 'target' => 'msg_a', 'sourceHandle' => 'reply-0'],
                ['id' => 'e2', 'source' => 'welcome', 'target' => 'msg_b', 'sourceHandle' => 'reply-0'],
                ['id' => 'e3', 'source' => 'welcome', 'target' => 'msg_a', 'sourceHandle' => 'reply-0'], // exact dup
                ['id' => 'e4', 'source' => 'welcome', 'target' => 'msg_a', 'sourceHandle' => 'default'],
                ['id' => 'e5', 'source' => 'welcome', 'target' => 'msg_b', 'sourceHandle' => 'default'],
            ],
        ]);

        $replyEdges = array_values(array_filter(
            $result['edges'],
            fn (array $edge): bool => ($edge['sourceHandle'] ?? '') === 'reply-0'
        ));
        $defaultEdges = array_values(array_filter(
            $result['edges'],
            fn (array $edge): bool => ($edge['sourceHandle'] ?? '') === 'default'
        ));

        $this->assertCount(2, $replyEdges);
        $this->assertSame(['msg_a', 'msg_b'], array_column($replyEdges, 'target'));
        $this->assertCount(2, $defaultEdges);
        $this->assertCount(4, $result['edges']);
    }
}
