<?php

namespace App\\Services;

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
}
