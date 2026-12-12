<?php

namespace Tests\\Unit;

use App\\Services\\ReaderSamplePageMapper;
use Tests\\TestCase;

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

        foreach ([true, false, '4', '0', 4.0, 0.0, null, [], new \\stdClass()] as $invalidPage) {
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
}
