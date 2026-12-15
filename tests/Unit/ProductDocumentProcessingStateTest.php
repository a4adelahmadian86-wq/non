<?php

namespace Tests\Unit;

use App\Services\ProductDocumentProcessingState;
use Tests\TestCase;

class ProductDocumentProcessingStateTest extends TestCase
{
    public function test_complete_extraction_enables_reader_without_external_semantic_review(): void
    {
        $state = app(ProductDocumentProcessingState::class)->derive(
            ['extraction_truncated' => false],
            ['groq_text' => 'not_configured'],
            0,
            0,
            true,
            4,
        );

        $this->assertSame('extracted', $state['status']);
        $this->assertTrue($state['reader_ready']);
        $this->assertTrue($state['completeness']['extraction_complete']);
        $this->assertFalse($state['completeness']['semantic_review_complete']);
    }

    public function test_truncated_extraction_never_enables_full_reader_or_audio(): void
    {
        $state = app(ProductDocumentProcessingState::class)->derive(
            ['extraction_truncated' => true],
            ['groq_text' => 'completed'],
            3,
            3,
            true,
            4,
        );

        $this->assertSame('partial', $state['status']);
        $this->assertFalse($state['reader_ready']);
        $this->assertFalse($state['completeness']['extraction_complete']);
    }

    public function test_complete_semantic_review_is_recorded_separately_from_extraction(): void
    {
        $state = app(ProductDocumentProcessingState::class)->derive(
            ['extraction_truncated' => false],
            ['groq_text' => 'completed'],
            3,
            3,
            true,
            4,
        );

        $this->assertSame('completed', $state['status']);
        $this->assertTrue($state['reader_ready']);
        $this->assertTrue($state['completeness']['semantic_review_complete']);
    }

    public function test_empty_or_page_less_extraction_does_not_enable_reader(): void
    {
        $empty = app(ProductDocumentProcessingState::class)->derive([], [], 0, 0, false, 4);
        $pageLess = app(ProductDocumentProcessingState::class)->derive([], [], 0, 0, true, 0);

        $this->assertSame('partial', $empty['status']);
        $this->assertFalse($empty['reader_ready']);
        $this->assertSame('extracted', $pageLess['status']);
        $this->assertFalse($pageLess['reader_ready']);
    }

    public function test_complete_image_only_visual_review_can_finish_knowledge_without_reader_pages(): void
    {
        $state = app(ProductDocumentProcessingState::class)->derive(
            [
                'detected_type' => 'image',
                'extraction_truncated' => false,
                'extracted_characters' => 0,
                'embedded_image_count' => 1,
                'visual_inventory_complete' => true,
                'visual_review_truncated' => false,
                'transcription_truncated' => false,
            ],
            ['groq_vision' => 'completed', 'groq_text' => 'not_requested'],
            0,
            0,
            false,
            0,
        );

        $this->assertSame('completed', $state['status']);
        $this->assertFalse($state['reader_ready']);
        $this->assertTrue($state['completeness']['semantic_review_complete']);
        $this->assertTrue($state['completeness']['analysis_batches_complete']);
    }


    public function test_complete_image_only_archive_can_finish_knowledge_without_text_chunks(): void
    {
        $state = app(ProductDocumentProcessingState::class)->derive(
            [
                'detected_type' => 'zip',
                'extraction_truncated' => false,
                'extracted_characters' => 0,
                'embedded_image_count' => 2,
                'visual_inventory_complete' => true,
                'visual_review_truncated' => false,
            ],
            ['groq_vision' => 'completed', 'groq_text' => 'not_requested'],
            0,
            0,
            false,
            0,
        );

        $this->assertSame('completed', $state['status']);
        $this->assertFalse($state['reader_ready']);
        $this->assertTrue($state['completeness']['semantic_review_complete']);
    }

    public function test_mixed_text_and_embedded_images_require_both_review_paths(): void
    {
        $inspection = [
            'detected_type' => 'docx',
            'extraction_truncated' => false,
            'transcription_truncated' => false,
            'extracted_characters' => 2400,
            'embedded_image_count' => 1,
            'visual_inventory_complete' => true,
            'visual_review_truncated' => false,
        ];

        $textOnlyReview = app(ProductDocumentProcessingState::class)->derive(
            $inspection,
            ['groq_text' => 'completed', 'groq_vision' => 'not_configured'],
            1,
            1,
            true,
            2,
        );
        $this->assertSame('extracted', $textOnlyReview['status']);
        $this->assertFalse($textOnlyReview['completeness']['semantic_review_complete']);

        $completeReview = app(ProductDocumentProcessingState::class)->derive(
            $inspection,
            ['groq_text' => 'completed', 'groq_vision' => 'completed'],
            1,
            1,
            true,
            2,
        );
        $this->assertSame('completed', $completeReview['status']);
        $this->assertTrue($completeReview['completeness']['semantic_review_complete']);
    }

    public function test_visual_truncation_and_unknown_inventory_block_semantic_completion(): void
    {
        $state = app(ProductDocumentProcessingState::class)->derive(
            [
                'detected_type' => 'pdf',
                'extraction_truncated' => false,
                'extracted_characters' => 2400,
                'embedded_image_count' => 7,
                'visual_inventory_complete' => true,
                'visual_review_truncated' => true,
            ],
            ['groq_text' => 'completed', 'groq_vision' => 'partial'],
            1,
            1,
            true,
            2,
        );
        $this->assertSame('extracted', $state['status']);
        $this->assertFalse($state['completeness']['semantic_review_complete']);

        $legacy = app(ProductDocumentProcessingState::class)->derive(
            ['detected_type' => 'pdf', 'extraction_truncated' => false, 'extracted_characters' => 2400],
            ['groq_text' => 'completed'],
            1,
            1,
            true,
            2,
        );
        $this->assertSame('extracted', $legacy['status']);
        $this->assertFalse($legacy['completeness']['semantic_review_complete']);
    }

    public function test_truncated_or_unverified_audio_transcription_blocks_completion(): void
    {
        $truncated = app(ProductDocumentProcessingState::class)->derive(
            [
                'detected_type' => 'audio',
                'extraction_truncated' => false,
                'transcription_truncated' => true,
                'visual_inventory_complete' => true,
            ],
            ['groq_text' => 'completed'],
            1,
            1,
            true,
            1,
        );
        $this->assertSame('partial', $truncated['status']);
        $this->assertFalse($truncated['completeness']['extraction_complete']);

        $unknown = app(ProductDocumentProcessingState::class)->derive(
            ['detected_type' => 'audio', 'extraction_truncated' => false],
            ['groq_text' => 'completed'],
            1,
            1,
            true,
            1,
        );
        $this->assertSame('partial', $unknown['status']);
        $this->assertFalse($unknown['completeness']['extraction_complete']);
    }

    public function test_cloudflare_text_and_vision_reviews_complete_the_same_pipeline_as_groq(): void
    {
        $state = app(ProductDocumentProcessingState::class)->derive(
            [
                'detected_type' => 'docx',
                'extraction_truncated' => false,
                'transcription_truncated' => false,
                'extracted_characters' => 2400,
                'embedded_image_count' => 1,
                'visual_inventory_complete' => true,
                'visual_review_truncated' => false,
            ],
            [
                'cloudflare_text' => 'completed',
                'cloudflare_vision' => 'completed',
                'cloudflare_transcription' => 'not_requested',
            ],
            1,
            1,
            true,
            2,
        );

        $this->assertSame('completed', $state['status']);
        $this->assertTrue($state['completeness']['semantic_review_complete']);
        $this->assertTrue($state['reader_ready']);
    }

    public function test_cloudflare_whisper_transcription_must_complete_before_audio_is_accepted(): void
    {
        $state = app(ProductDocumentProcessingState::class)->derive(
            [
                'detected_type' => 'audio',
                'extraction_truncated' => false,
                'transcription_truncated' => false,
                'visual_inventory_complete' => true,
                'extracted_characters' => 1200,
            ],
            [
                'cloudflare_text' => 'completed',
                'cloudflare_transcription' => 'completed',
            ],
            1,
            1,
            true,
            1,
        );

        $this->assertSame('completed', $state['status']);
        $this->assertTrue($state['completeness']['transcription_complete']);
        $this->assertTrue($state['completeness']['semantic_review_complete']);
    }

    public function test_visual_review_alone_does_not_complete_a_document_with_unreviewed_text(): void
    {
        $state = app(ProductDocumentProcessingState::class)->derive(
            ['extraction_truncated' => false, 'extracted_characters' => 2400],
            ['groq_vision' => 'completed', 'groq_text' => 'not_configured'],
            0,
            0,
            true,
            0,
        );

        $this->assertSame('extracted', $state['status']);
        $this->assertFalse($state['completeness']['semantic_review_complete']);
    }


    public function test_broker_canonical_text_vision_and_audio_statuses_are_accepted(): void
    {
        $state = app(ProductDocumentProcessingState::class)->derive(
            [
                'detected_type' => 'pdf',
                'extraction_truncated' => false,
                'transcription_truncated' => false,
                'extracted_characters' => 2400,
                'embedded_image_count' => 1,
                'visual_inventory_complete' => true,
                'visual_review_truncated' => false,
            ],
            [
                'provider_broker_text' => 'completed',
                'provider_broker_vision' => 'completed',
                'provider_broker_transcription' => 'not_requested',
            ],
            1,
            1,
            true,
            2,
        );

        $this->assertSame('completed', $state['status']);
        $this->assertTrue($state['completeness']['semantic_review_complete']);
        $this->assertTrue($state['reader_ready']);
    }



    public function test_broker_audio_transcription_status_is_required_for_complete_audio_review(): void
    {
        $base = [
            'detected_type' => 'audio',
            'extraction_truncated' => false,
            'transcription_truncated' => false,
            'visual_inventory_complete' => true,
            'extracted_characters' => 1200,
        ];

        $incomplete = app(ProductDocumentProcessingState::class)->derive(
            $base,
            ['provider_broker_text' => 'completed'],
            1,
            1,
            true,
            1,
        );
        $this->assertSame('partial', $incomplete['status']);
        $this->assertFalse($incomplete['completeness']['transcription_complete']);

        $complete = app(ProductDocumentProcessingState::class)->derive(
            $base,
            [
                'provider_broker_text' => 'completed',
                'provider_broker_transcription' => 'completed',
            ],
            1,
            1,
            true,
            1,
        );
        $this->assertSame('completed', $complete['status']);
        $this->assertTrue($complete['completeness']['transcription_complete']);
    }


}
