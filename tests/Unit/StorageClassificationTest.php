<?php

namespace Tests\Unit;

use App\Services\Storage\StorageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StorageClassificationTest extends TestCase
{
    #[DataProvider('classificationCases')]
    public function test_only_validated_knowledge_bundles_are_routed_to_iran(string $classification, string $expected): void
    {
        $knowledgeBundle = $classification === StorageManager::CRITICAL && $expected === 'iran_primary';
        $drive = StorageManager::driveForStoragePolicy($classification, $knowledgeBundle);
        $this->assertSame($expected, $drive);
    }

    public static function classificationCases(): array
    {
        return [
            'ordinary critical product file' => [StorageManager::CRITICAL, 'foreign_primary'],
            'validated knowledge bundle' => [StorageManager::CRITICAL, 'iran_primary'],
            'editor attachment' => [StorageManager::NON_CRITICAL, 'foreign_primary'],
            'unknown classifications default outside the knowledge bucket' => ['unknown', 'foreign_primary'],
        ];
    }
}