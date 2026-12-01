<?php

declare(strict_types=1);

namespace Tests\Unit\Webhooks;

use App\Domains\Webhooks\Handlers\InboundMessageHandler;
use ReflectionMethod;
use Tests\TestCase;

class InboundInteractiveReplyParseTest extends TestCase
{
    /**
     * @return array{body: string, is_interactive: bool, metadata: array<string, mixed>}
     */
    private function parse(array $item): array
    {
        $handler = app(InboundMessageHandler::class);
        $method = new ReflectionMethod(InboundMessageHandler::class, 'parseInboundMessage');
        $method->setAccessible(true);

        /** @var array{body: string, is_interactive: bool, metadata: array<string, mixed>} $result */
        $result = $method->invoke($handler, $item);

        return $result;
    }

    public function test_parses_button_reply_title_and_id(): void
    {
        $result = $this->parse([
            'Type' => 'INTERACTIVE',
            'Message' => json_encode([
                'type' => 'interactive',
                'interactive' => [
                    'type' => 'button_reply',
                    'button_reply' => [
                        'id' => 'btn_sales',
                        'title' => 'Sales',
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertTrue($result['is_interactive']);
        $this->assertSame('Sales', $result['body']);
        $this->assertSame('btn_sales', $result['metadata']['interactive_reply_id']);
        $this->assertSame('button_reply', $result['metadata']['interactive_reply_type']);
        $this->assertIsArray($result['metadata']['interactive']);
    }

    public function test_parses_list_reply_title_and_id(): void
    {
        $result = $this->parse([
            'Type' => 'INTERACTIVE',
            'Message' => json_encode([
                'interactive' => [
                    'type' => 'list_reply',
                    'list_reply' => [
                        'id' => 'row_b',
                        'title' => 'Option B',
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertTrue($result['is_interactive']);
        $this->assertSame('Option B', $result['body']);
        $this->assertSame('row_b', $result['metadata']['interactive_reply_id']);
    }

    public function test_parses_nfm_reply_from_message_json(): void
    {
        $result = $this->parse([
            'Type' => 'INTERACTIVE',
            'Message' => json_encode([
                'type' => 'interactive',
                'interactive' => [
                    'type' => 'nfm_reply',
                    'nfm_reply' => [
                        'name' => 'lead_form',
                        'body' => 'Sent',
                        'response_json' => json_encode([
                            'full_name' => 'Riya',
                            'city' => 'Mumbai',
                        ], JSON_THROW_ON_ERROR),
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertTrue($result['is_interactive']);
        $this->assertSame('Form submitted: lead_form', $result['body']);
        $this->assertSame('nfm_reply', $result['metadata']['interactive_reply_type']);
        $this->assertSame('Riya', json_decode(
            (string) $result['metadata']['interactive']['nfm_reply']['response_json'],
            true
        )['full_name'] ?? null);
    }

    public function test_parses_cloud_api_nfm_reply_on_item_without_message_field(): void
    {
        $result = $this->parse([
            'from' => '918888800001',
            'id' => 'wamid.flow1',
            'type' => 'interactive',
            'interactive' => [
                'type' => 'nfm_reply',
                'nfm_reply' => [
                    'name' => 'booking',
                    'body' => 'Sent',
                    'response_json' => '{"appointment_date":"2026-11-05"}',
                ],
            ],
        ]);

        $this->assertTrue($result['is_interactive']);
        $this->assertSame('Form submitted: booking', $result['body']);
        $this->assertSame('nfm_reply', $result['metadata']['interactive_reply_type']);
        $this->assertSame(
            '2026-11-05',
            json_decode((string) $result['metadata']['nfm_reply']['response_json'], true)['appointment_date'] ?? null
        );
    }

    public function test_parses_nfm_when_message_is_sent_but_interactive_is_on_item(): void
    {
        $result = $this->parse([
            'Type' => 'INTERACTIVE',
            'Message' => 'Sent',
            'interactive' => [
                'type' => 'nfm_reply',
                'nfm_reply' => [
                    'name' => 'survey',
                    'body' => 'Sent',
                    'response_json' => '{"score":"5"}',
                ],
            ],
        ]);

        $this->assertTrue($result['is_interactive']);
        $this->assertSame('Form submitted: survey', $result['body']);
        $this->assertArrayHasKey('nfm_reply', $result['metadata']['interactive']);
    }

    public function test_plain_text_message_unchanged(): void
    {
        $result = $this->parse([
            'Type' => 'TEXT',
            'Message' => 'hello world',
        ]);

        $this->assertFalse($result['is_interactive']);
        $this->assertSame('hello world', $result['body']);
        $this->assertSame([], $result['metadata']);
    }

    public function test_json_text_payload_extracts_text_field(): void
    {
        $result = $this->parse([
            'Type' => 'TEXT',
            'Message' => json_encode(['text' => 'hi there'], JSON_THROW_ON_ERROR),
        ]);

        $this->assertFalse($result['is_interactive']);
        $this->assertSame('hi there', $result['body']);
    }

    public function test_nested_cloud_api_text_body_is_extracted(): void
    {
        $result = $this->parse([
            'Type' => 'TEXT',
            'Message' => json_encode([
                'type' => 'text',
                'text' => [
                    'body' => 'Need pricing',
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertFalse($result['is_interactive']);
        $this->assertSame('Need pricing', $result['body']);
    }

    public function test_message_object_payload_extracts_text_body(): void
    {
        $result = $this->parse([
            'Type' => 'TEXT',
            'From' => '918888800001',
            'Message' => [
                'text' => [
                    'body' => 'Hello from object',
                ],
            ],
        ]);

        $this->assertFalse($result['is_interactive']);
        $this->assertSame('Hello from object', $result['body']);
    }

    public function test_image_message_extracts_media_url_and_caption(): void
    {
        $result = $this->parse([
            'Type' => 'IMAGE',
            'Message' => json_encode([
                'link' => 'https://cdn.example.com/photo.jpg',
                'text' => 'Look at this',
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertFalse($result['is_interactive']);
        $this->assertSame('Look at this', $result['body']);
        $this->assertSame('https://cdn.example.com/photo.jpg', $result['metadata']['media_url']);
    }

    public function test_audio_message_extracts_alibaba_url_filename_and_mimetype(): void
    {
        $result = $this->parse([
            'Type' => 'AUDIO',
            'Message' => json_encode([
                'url' => 'https://cdn.example.com/voice.ogg',
                'filename' => 'voice.ogg',
                'mimeType' => 'audio/ogg; codecs=opus',
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame('https://cdn.example.com/voice.ogg', $result['metadata']['media_url']);
        $this->assertSame('voice.ogg', $result['metadata']['file_name']);
        $this->assertSame('audio/ogg; codecs=opus', $result['metadata']['file_type']);
    }

    public function test_video_message_extracts_url_caption_and_mimetype(): void
    {
        $result = $this->parse([
            'Type' => 'VIDEO',
            'Message' => json_encode([
                'url' => 'https://cdn.example.com/clip.mp4',
                'filename' => 'clip.mp4',
                'mimeType' => 'video/mp4',
                'caption' => 'Watch this',
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame('Watch this', $result['body']);
        $this->assertSame('https://cdn.example.com/clip.mp4', $result['metadata']['media_url']);
        $this->assertSame('clip.mp4', $result['metadata']['file_name']);
        $this->assertSame('video/mp4', $result['metadata']['file_type']);
    }

    public function test_nested_video_object_extracts_link(): void
    {
        $result = $this->parse([
            'Type' => 'VIDEO',
            'Message' => json_encode([
                'video' => [
                    'link' => 'https://cdn.example.com/nested.mp4',
                    'caption' => 'Nested video',
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame('Nested video', $result['body']);
        $this->assertSame('https://cdn.example.com/nested.mp4', $result['metadata']['media_url']);
    }

    public function test_voice_type_maps_media_url_like_audio(): void
    {
        $result = $this->parse([
            'Type' => 'VOICE',
            'Message' => json_encode([
                'url' => 'https://cdn.example.com/ptt.ogg',
                'mimeType' => 'audio/ogg',
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame('https://cdn.example.com/ptt.ogg', $result['metadata']['media_url']);
        $this->assertSame('audio/ogg', $result['metadata']['file_type']);
    }

    public function test_document_message_extracts_link_and_filename(): void
    {
        $result = $this->parse([
            'Type' => 'DOCUMENT',
            'Message' => json_encode([
                'link' => 'https://cdn.example.com/invoice.pdf',
                'fileName' => 'invoice.pdf',
                'fileType' => 'application/pdf',
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame('https://cdn.example.com/invoice.pdf', $result['metadata']['media_url']);
        $this->assertSame('invoice.pdf', $result['metadata']['file_name']);
        $this->assertSame('application/pdf', $result['metadata']['file_type']);
    }

    public function test_document_message_extracts_url_mimetype_and_nested_name(): void
    {
        $result = $this->parse([
            'Type' => 'DOCUMENT',
            'Message' => json_encode([
                'url' => 'https://cdn.example.com/contract.docx',
                'mimeType' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'document' => [
                    'name' => 'contract.docx',
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame('https://cdn.example.com/contract.docx', $result['metadata']['media_url']);
        $this->assertSame('contract.docx', $result['metadata']['file_name']);
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            $result['metadata']['file_type'],
        );
    }

    public function test_nested_document_object_extracts_link_and_filename(): void
    {
        $result = $this->parse([
            'Type' => 'DOCUMENT',
            'Message' => json_encode([
                'document' => [
                    'link' => 'https://cdn.example.com/nested-invoice.pdf',
                    'fileName' => 'nested-invoice.pdf',
                    'mimeType' => 'application/pdf',
                    'caption' => 'Please review',
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame('Please review', $result['body']);
        $this->assertSame('https://cdn.example.com/nested-invoice.pdf', $result['metadata']['media_url']);
        $this->assertSame('nested-invoice.pdf', $result['metadata']['file_name']);
        $this->assertSame('application/pdf', $result['metadata']['file_type']);
    }

    public function test_plain_image_url_becomes_media_url(): void
    {
        $result = $this->parse([
            'Type' => 'IMAGE',
            'Message' => 'https://cdn.example.com/legacy-style.jpg',
        ]);

        $this->assertSame('https://cdn.example.com/legacy-style.jpg', $result['metadata']['media_url']);
        $this->assertSame('https://cdn.example.com/legacy-style.jpg', $result['body']);
    }

    public function test_location_message_extracts_coordinates(): void
    {
        $result = $this->parse([
            'Type' => 'LOCATION',
            'Message' => json_encode([
                'latitude' => '28.6139',
                'longitude' => '77.2090',
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame(28.6139, $result['metadata']['latitude']);
        $this->assertSame(77.2090, $result['metadata']['longitude']);
    }

    public function test_reaction_message_extracts_emoji_and_target_id(): void
    {
        $result = $this->parse([
            'Type' => 'REACTION',
            'ContextMessageId' => 'wamid.original123',
            'Message' => json_encode([
                'messageId' => 'wamid.original123',
                'emoji' => '👍',
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertFalse($result['is_interactive']);
        $this->assertSame('👍', $result['body']);
        $this->assertSame('👍', $result['metadata']['reaction_emoji']);
        $this->assertSame('wamid.original123', $result['metadata']['reacted_message_id']);
    }

    public function test_cloud_api_reaction_nested_object(): void
    {
        $result = $this->parse([
            'Type' => 'REACTION',
            'Message' => json_encode([
                'type' => 'reaction',
                'reaction' => [
                    'message_id' => 'wamid.target456',
                    'emoji' => '❤️',
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame('❤️', $result['body']);
        $this->assertSame('❤️', $result['metadata']['reaction_emoji']);
        $this->assertSame('wamid.target456', $result['metadata']['reacted_message_id']);
    }

    public function test_empty_reaction_emoji_means_removed(): void
    {
        $result = $this->parse([
            'Type' => 'REACTION',
            'Message' => json_encode([
                'messageId' => 'wamid.x',
                'emoji' => '',
            ], JSON_THROW_ON_ERROR),
        ]);

        $this->assertSame('Reaction removed', $result['body']);
        $this->assertTrue($result['metadata']['reaction_removed']);
        $this->assertSame('wamid.x', $result['metadata']['reacted_message_id']);
    }

    public function test_plain_emoji_reaction_body(): void
    {
        $result = $this->parse([
            'Type' => 'REACTION',
            'ContextMessageId' => 'wamid.plain',
            'Message' => '😂',
        ]);

        $this->assertSame('😂', $result['body']);
        $this->assertSame('😂', $result['metadata']['reaction_emoji']);
        $this->assertSame('wamid.plain', $result['metadata']['reacted_message_id']);
    }

    public function test_maps_reaction_type(): void
    {
        $handler = app(InboundMessageHandler::class);
        $method = new ReflectionMethod(InboundMessageHandler::class, 'mapMessageType');
        $method->setAccessible(true);

        $this->assertSame(
            \App\Enums\MessageType::Reaction,
            $method->invoke($handler, 'REACTION'),
        );
    }
}
