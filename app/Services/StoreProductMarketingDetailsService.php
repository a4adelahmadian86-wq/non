<?php

namespace App\Services;

use App\Models\StoreProduct;
use App\Models\StoreProductAudience;
use App\Models\StoreProductFaq;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class StoreProductMarketingDetailsService
{
    /**
     * Save seller-authored FAQs and target-audience descriptions without deleting
     * historical rows. Omitted rows are deactivated, not removed.
     *
     * @param array<int, array<string, mixed>> $faqs
     * @param array<int, array<string, mixed>> $audiences
     */
    public function save(StoreProduct $product, array $faqs, array $audiences): void
    {
        // Normalize user-authored text before length/presence validation so
        // whitespace-only values cannot pass validation and become empty rows.
        $faqs = array_map(static function ($item) {
            if (! is_array($item)) {
                return $item;
            }

            foreach (['question', 'answer'] as $field) {
                if (isset($item[$field]) && is_string($item[$field])) {
                    $item[$field] = trim($item[$field]);
                }
            }

            return $item;
        }, $faqs);

        $audiences = array_map(static function ($item) {
            if (! is_array($item)) {
                return $item;
            }

            foreach (['name', 'description'] as $field) {
                if (isset($item[$field]) && is_string($item[$field])) {
                    $item[$field] = trim($item[$field]);
                }
            }

            return $item;
        }, $audiences);

        $validated = Validator::make(
            ['faqs' => $faqs, 'audiences' => $audiences],
            [
                'faqs' => ['present', 'array', 'max:30'],
                'faqs.*' => ['required', 'array'],
                'faqs.*.id' => ['nullable', 'integer', 'min:1', 'distinct'],
                'faqs.*.question' => ['required', 'string', 'min:3', 'max:500'],
                'faqs.*.answer' => ['required', 'string', 'min:2', 'max:10000'],
                'faqs.*.sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
                'faqs.*.is_active' => ['sometimes', static function ($attribute, $value, $fail): void {
                    if (! in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true)) {
                        $fail('The '.$attribute.' field must be true or false.');
                    }
                }],
                'audiences' => ['present', 'array', 'max:20'],
                'audiences.*' => ['required', 'array'],
                'audiences.*.id' => ['nullable', 'integer', 'min:1', 'distinct'],
                'audiences.*.name' => ['required', 'string', 'min:2', 'max:160'],
                'audiences.*.description' => ['nullable', 'string', 'max:2000'],
                'audiences.*.sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
                'audiences.*.is_active' => ['sometimes', static function ($attribute, $value, $fail): void {
                    if (! in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true)) {
                        $fail('The '.$attribute.' field must be true or false.');
                    }
                }],
            ]
        )->validate();

        DB::transaction(function () use ($product, $validated): void {
            // Serialize edits for this product and re-check its type against the
            // authoritative row, rather than trusting a potentially stale model.
            $lockedProduct = StoreProduct::query()
                ->whereKey($product->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($lockedProduct->type, ['digital_file', 'course'], true)) {
                throw new InvalidArgumentException('Marketing details are supported only for digital-file and course products.');
            }

            $faqIds = [];
            foreach ($validated['faqs'] as $index => $item) {
                $faq = $this->ownedRecord(StoreProductFaq::query(), $lockedProduct, $item['id'] ?? null);
                $faq->fill([
                    'question' => trim($item['question']),
                    'answer' => trim($item['answer']),
                    'sort_order' => (int) ($item['sort_order'] ?? $index),
                    'is_active' => array_key_exists('is_active', $item)
                        ? filter_var($item['is_active'], FILTER_VALIDATE_BOOLEAN)
                        : true,
                ]);
                $faq->product()->associate($lockedProduct);
                $faq->save();
                $faqIds[] = $faq->getKey();
            }

            $audienceIds = [];
            foreach ($validated['audiences'] as $index => $item) {
                $audience = $this->ownedRecord(StoreProductAudience::query(), $lockedProduct, $item['id'] ?? null);
                $audience->fill([
                    'name' => trim($item['name']),
                    'description' => isset($item['description']) ? trim($item['description']) : null,
                    'sort_order' => (int) ($item['sort_order'] ?? $index),
                    'is_active' => array_key_exists('is_active', $item)
                        ? filter_var($item['is_active'], FILTER_VALIDATE_BOOLEAN)
                        : true,
                ]);
                $audience->product()->associate($lockedProduct);
                $audience->save();
                $audienceIds[] = $audience->getKey();
            }

            // Preserve omitted rows for audit/history; only change their visibility.
            StoreProductFaq::query()
                ->where('product_id', $lockedProduct->getKey())
                ->whereNotIn('id', $faqIds)
                ->update(['is_active' => false, 'updated_at' => now()]);
            StoreProductAudience::query()
                ->where('product_id', $lockedProduct->getKey())
                ->whereNotIn('id', $audienceIds)
                ->update(['is_active' => false, 'updated_at' => now()]);
        }, 3);
    }

    private function ownedRecord($query, StoreProduct $product, mixed $id): StoreProductFaq|StoreProductAudience
    {
        if ($id === null) {
            return $query->getModel()->newInstance();
        }

        $record = $query
            ->where('product_id', $product->getKey())
            ->whereKey($id)
            ->lockForUpdate()
            ->first();

        if (! $record) {
            throw ValidationException::withMessages([
                'details' => 'One of the submitted detail records does not belong to this product.',
            ]);
        }

        return $record;
    }
}
