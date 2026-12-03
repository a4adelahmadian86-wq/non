<?php

namespace Tests\Unit;

use App\Services\Storage\StorageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StorageClassificationTest extends TestCase
{
    #[DataProvider('classificationCases')]
    public function test_storage_classification_respects_data_domain(string $classification, bool $knowledgeBundle, bool $productAsset, string $expected): void
    {
        $this->assertSame($expected, StorageManager::driveForStoragePolicy($classification, $knowledgeBundle, $productAsset));
    }

    public static function classificationCases(): array
    {
        return [
            'private critical attachment' => [StorageManager::CRITICAL, false, false, 'local_private'],
            'product critical asset' => [StorageManager::CRITICAL, false, true, 'foreign_primary'],
            'validated knowledge bundle' => [StorageManager::CRITICAL, true, false, 'iran_primary'],
            'editor attachment' => [StorageManager::NON_CRITICAL, false, false, 'foreign_primary'],
            'unknown classifications default outside the knowledge bucket' => ['unknown', true, false, 'local_private'],
        ];
    }
}