<?php

namespace App\Services;

class ReaderSamplePageMapper
{
    /**
     * Normalize the source-page list persisted with a generated sample PDF.
     *
     * The order is significant: the first selected source page becomes sample
     * page 1, the second becomes sample page 2, and so on.
     *
     * @param  array<mixed>  $selectedSourcePages
     * @return list<int>
     */
    public function normalizeSelectedPages(array $selectedSourcePages): array
    {
        $normalized = [];
        $seen = [];

        foreach ($selectedSourcePages as $page) {
            if (! is_int($page) || $page < 1 || isset($seen[$page])) {
                continue;
            }

            $seen[$page] = true;
            $normalized[] = $page;
        }

        return $normalized;
    }

    /**
     * Map a one-based source PDF page to its one-based position in the sample.
     *
     * Invalid page values and source pages not selected for the sample return
     * null. There is intentionally no fallback to the original page number.
     *
     * @param  array<mixed>  $selectedSourcePages
     */
    public function mapSourcePageToSamplePage(array $selectedSourcePages, mixed $sourcePage): ?int
    {
        if (! is_int($sourcePage) || $sourcePage < 1) {
            return null;
        }

        foreach ($this->normalizeSelectedPages($selectedSourcePages) as $index => $selectedSourcePage) {
            if ($selectedSourcePage === $sourcePage) {
                return $index + 1;
            }
        }

        return null;
    }

    /**
     * Create the safe, sample-relative presentation data for a discussion anchor.
     *
     * Discussion anchors store source-document page numbers, while a generated
     * sample PDF contains only the ordered pages selected at upload time. This
     * method maps the source page to its sample position and returns only fields
     * that are safe to render for that sample. An unselected or invalid source
     * page intentionally produces no page number, quote, offsets or context.
     *
     * @param  array<string, mixed>  $discussion
     * @param  array<mixed>  $selectedSourcePages
     * @return array{available: bool, section: ?int, page: ?int, quote: ?string, start: ?int, end: ?int, context: ?string}
     */
    public function presentDiscussionAnchorForSample(array $discussion, array $selectedSourcePages): array
    {
        $samplePage = $this->mapSourcePageToSamplePage(
            $selectedSourcePages,
            $discussion['anchor_page'] ?? null,
        );

        if ($samplePage === null) {
            return [
                'available' => false,
                'section' => null,
                'page' => null,
                'quote' => null,
                'start' => null,
                'end' => null,
                'context' => null,
            ];
        }

        $quoteValue = $discussion['anchor_quote'] ?? null;
        $quote = is_string($quoteValue) && trim($quoteValue) !== ''
            ? $quoteValue
            : null;

        $startValue = $discussion['anchor_start'] ?? null;
        $endValue = $discussion['anchor_end'] ?? null;
        $start = is_int($startValue) && $startValue >= 0 ? $startValue : null;
        $end = is_int($endValue) && $endValue >= 0 ? $endValue : null;

        // Offsets are meaningful only as a complete, non-empty range for a quote.
        if ($quote === null || $start === null || $end === null || $end <= $start) {
            $start = null;
            $end = null;
        }

        $contextValue = $discussion['anchor_context'] ?? null;
        $context = $quote !== null && is_string($contextValue) && trim($contextValue) !== ''
            ? $contextValue
            : null;

        $sectionValue = $discussion['anchor_section'] ?? null;
        $section = is_int($sectionValue) && $sectionValue >= 0 ? $sectionValue : 0;

        return [
            'available' => true,
            'section' => $section,
            'page' => $samplePage,
            'quote' => $quote,
            'start' => $start,
            'end' => $end,
            'context' => $context,
        ];
    }
}
