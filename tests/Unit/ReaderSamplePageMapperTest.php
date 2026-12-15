<?php

namespace Tests\Unit;

use App\Services\ReaderSamplePageMapper;
use Tests\TestCase;

class ReaderSamplePageMapperTest extends TestCase
{
    public function test_maps_source_pages_to_their_ordered_sample_positions(): void
    {
        $mapper = new ReaderSamplePageMapper();

        $this->assertSame(1, $mapper->mapSourcePageToSamplePage([4, 2], 4));
        $this->assertSame(2, $mapper->mapSourcePageToSamplePage([4, 2], 2));
    }

    public function test_normalizes_duplicates_without_changing_first_occurrence_order(): void
    {
        $mapper = new ReaderSamplePageMapper();

        $this->assertSame([4, 2, 7], $mapper->normalizeSelectedPages([4, 2, 4, 7, 2]));
        $this->assertSame(2, $mapper->mapSourcePageToSamplePage([4, 2, 4], 2));
    }

    public function test_ignores_invalid_members_of_the_selected_page_list(): void
    {
        $mapper = new ReaderSamplePageMapper();

        $this->assertSame([4, 2], $mapper->normalizeSelectedPages([
            4,
            '2',
            0,
            -1,
            true,
            false,
            2.0,
            null,
            [],
            2,
        ]));
    }

    public function test_returns_null_for_unselected_source_pages_without_fallback(): void
    {
        $mapper = new ReaderSamplePageMapper();

        $this->assertNull($mapper->mapSourcePageToSamplePage([4, 2], 3));
        $this->assertNull($mapper->mapSourcePageToSamplePage([], 4));
        $this->assertNull($mapper->mapSourcePageToSamplePage([], 1));
    }

    public function test_returns_null_for_non_integer_source_page_values(): void
    {
        $mapper = new ReaderSamplePageMapper();

        foreach ([true, false, '4', '0', 4.0, 0.0, null, [], new \stdClass()] as $invalidPage) {
            $this->assertNull(
                $mapper->mapSourcePageToSamplePage([4, 2], $invalidPage),
                'Expected invalid source page value to be rejected: '.get_debug_type($invalidPage),
            );
        }
    }

    public function test_returns_null_for_zero_and_negative_source_pages(): void
    {
        $mapper = new ReaderSamplePageMapper();

        $this->assertNull($mapper->mapSourcePageToSamplePage([4, 2], 0));
        $this->assertNull($mapper->mapSourcePageToSamplePage([4, 2], -1));
    }

    public function test_handles_sparse_and_reordered_selection_lists_deterministically(): void
    {
        $mapper = new ReaderSamplePageMapper();
        $selectedPages = [12 => 9, 3 => 5, 20 => 1];

        $this->assertSame([9, 5, 1], $mapper->normalizeSelectedPages($selectedPages));
        $this->assertSame(1, $mapper->mapSourcePageToSamplePage($selectedPages, 9));
        $this->assertSame(2, $mapper->mapSourcePageToSamplePage($selectedPages, 5));
        $this->assertSame(3, $mapper->mapSourcePageToSamplePage($selectedPages, 1));
    }

    public function test_empty_selection_normalizes_to_an_empty_list(): void
    {
        $this->assertSame([], (new ReaderSamplePageMapper())->normalizeSelectedPages([]));
    }

    public function test_presents_selected_discussion_anchors_at_their_sample_page_positions(): void
    {
        $mapper = new ReaderSamplePageMapper();
        $selectedPages = [4, 2];

        $presentation = $mapper->presentDiscussionAnchorForSample([
            'anchor_section' => 0,
            'anchor_page' => 2,
            'anchor_quote' => 'عبارت انتخاب‌شده',
            'anchor_start' => 14,
            'anchor_end' => 30,
            'anchor_context' => 'متن پیشین عبارت انتخاب‌شده متن پسین',
        ], $selectedPages);

        $this->assertSame([
            'available' => true,
            'section' => 0,
            'page' => 2,
            'quote' => 'عبارت انتخاب‌شده',
            'start' => 14,
            'end' => 30,
            'context' => 'متن پیشین عبارت انتخاب‌شده متن پسین',
        ], $presentation);
    }

    public function test_presents_reordered_sparse_duplicate_source_pages_deterministically(): void
    {
        $mapper = new ReaderSamplePageMapper();
        $selectedPages = [12 => 9, 3 => 5, 20 => 1, 21 => 9];

        $discussion = [
            'anchor_section' => 0,
            'anchor_page' => 5,
            'anchor_quote' => 'نقل‌قول صفحه انتخاب‌شده',
            'anchor_start' => 0,
            'anchor_end' => 24,
            'anchor_context' => 'زمینه متن',
        ];

        $expected = [
            'available' => true,
            'section' => 0,
            'page' => 2,
            'quote' => 'نقل‌قول صفحه انتخاب‌شده',
            'start' => 0,
            'end' => 24,
            'context' => 'زمینه متن',
        ];

        $this->assertSame($expected, $mapper->presentDiscussionAnchorForSample($discussion, $selectedPages));
        $this->assertSame($expected, $mapper->presentDiscussionAnchorForSample($discussion, $selectedPages));
    }

    public function test_hides_all_source_anchor_details_when_source_page_is_not_in_the_sample(): void
    {
        $mapper = new ReaderSamplePageMapper();

        $presentation = $mapper->presentDiscussionAnchorForSample([
            'anchor_section' => 3,
            'anchor_page' => 3,
            'anchor_quote' => 'این نقل‌قول نباید برای نمونه افشا شود',
            'anchor_start' => 80,
            'anchor_end' => 118,
            'anchor_context' => 'متن محرمانه پیرامون نقل‌قول',
        ], [4, 2]);

        $this->assertSame([
            'available' => false,
            'section' => null,
            'page' => null,
            'quote' => null,
            'start' => null,
            'end' => null,
            'context' => null,
        ], $presentation);
        $this->assertStringNotContainsString('این نقل‌قول نباید برای نمونه افشا شود', json_encode($presentation, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('متن محرمانه پیرامون نقل‌قول', json_encode($presentation, JSON_UNESCAPED_UNICODE));
    }

    public function test_invalid_source_page_values_are_unavailable_without_leaking_anchor_data(): void
    {
        $mapper = new ReaderSamplePageMapper();

        foreach ([true, false, '4', 4.0, 0, -1, null] as $invalidPage) {
            $presentation = $mapper->presentDiscussionAnchorForSample([
                'anchor_page' => $invalidPage,
                'anchor_quote' => 'نباید نمایش داده شود',
                'anchor_start' => 1,
                'anchor_end' => 10,
                'anchor_context' => 'زمینه نباید نمایش داده شود',
            ], [4, 2]);

            $this->assertFalse($presentation['available']);
            $this->assertNull($presentation['page']);
            $this->assertNull($presentation['quote']);
            $this->assertNull($presentation['start']);
            $this->assertNull($presentation['end']);
            $this->assertNull($presentation['context']);
        }
    }

    public function test_selected_page_without_valid_quote_metadata_remains_a_page_only_anchor(): void
    {
        $mapper = new ReaderSamplePageMapper();

        $presentation = $mapper->presentDiscussionAnchorForSample([
            'anchor_section' => 'invalid',
            'anchor_page' => 4,
            'anchor_quote' => '   ',
            'anchor_start' => 12,
            'anchor_end' => 20,
            'anchor_context' => 'نباید مستقل از نقل‌قول نمایش داده شود',
        ], [4, 2]);

        $this->assertSame([
            'available' => true,
            'section' => 0,
            'page' => 1,
            'quote' => null,
            'start' => null,
            'end' => null,
            'context' => null,
        ], $presentation);
    }

    public function test_invalid_or_incomplete_quote_offsets_are_not_returned(): void
    {
        $mapper = new ReaderSamplePageMapper();
        $invalidRanges = [
            [null, 12],
            [12, null],
            [-1, 12],
            [12, 11],
            ['12', 24],
            [12, 24.0],
        ];

        foreach ($invalidRanges as [$start, $end]) {
            $presentation = $mapper->presentDiscussionAnchorForSample([
                'anchor_page' => 4,
                'anchor_quote' => 'نقل‌قول',
                'anchor_start' => $start,
                'anchor_end' => $end,
                'anchor_context' => 'زمینه نقل‌قول',
            ], [4, 2]);

            $this->assertTrue($presentation['available']);
            $this->assertSame(1, $presentation['page']);
            $this->assertNull($presentation['start']);
            $this->assertNull($presentation['end']);
            $this->assertSame('نقل‌قول', $presentation['quote']);
            $this->assertSame('زمینه نقل‌قول', $presentation['context']);
        }
    }

    public function test_presentation_does_not_mutate_discussion_or_selected_page_inputs(): void
    {
        $mapper = new ReaderSamplePageMapper();
        $discussion = [
            'anchor_section' => 0,
            'anchor_page' => 2,
            'anchor_quote' => 'نقل‌قول',
            'anchor_start' => 3,
            'anchor_end' => 9,
            'anchor_context' => 'زمینه',
        ];
        $selectedPages = [8 => 4, 2 => 2, 12 => 4];
        $originalDiscussion = $discussion;
        $originalSelectedPages = $selectedPages;

        $mapper->presentDiscussionAnchorForSample($discussion, $selectedPages);

        $this->assertSame($originalDiscussion, $discussion);
        $this->assertSame($originalSelectedPages, $selectedPages);
    }
}
