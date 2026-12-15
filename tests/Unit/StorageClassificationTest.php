<?php

namespace Tests\Unit;

use App\Services\Storage\StorageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StorageClassificationTest extends TestCase
{
    #[DataProvider('classificationCases')]
    public function test_storage_classification_respects_knowledge_and_product_boundaries(string $classification, bool $knowledgeBundle, bool $productAsset, string $expected): void
    {
        $this->assertSame($expected, StorageManager::driveForStoragePolicy($classification, $knowledgeBundle, $productAsset));
    }

    public static function classificationCases(): array
    {
        return [
            'only validated knowledge bundle uses Iran' => [StorageManager::CRITICAL, true, false, 'iran_primary'],
            'private critical non-product data stays local' => [StorageManager::CRITICAL, false, false, 'local_private'],
            'critical product asset goes to Iran product drive' => [StorageManager::CRITICAL, false, true, 'iran_product_primary'],
            'editor attachment goes to foreign drive' => [StorageManager::NON_CRITICAL, false, false, 'foreign_primary'],
            'product download goes to Iran product drive' => [StorageManager::NON_CRITICAL, false, true, 'iran_product_primary'],
            'unknown classification stays outside Iran' => ['unknown', false, false, 'local_private'],
        ];
    }
}