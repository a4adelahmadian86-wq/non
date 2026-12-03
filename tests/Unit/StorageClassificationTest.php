<?php

namespace Tests\Unit;

use App\Services\Storage\StorageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StorageClassificationTest extends TestCase
{
    #[DataProvider('classificationCases')]
    public function test_only_validated_knowledge_bundles_are_routed_to_iran(string $classification, bool $knowledgeBundle, string $expected): void
    {
        $this->assertSame($expected, StorageManager::driveForStoragePolicy($classification, $knowledgeBundle));
    }

    public static function classificationCases(): array
    {
        return [
            'ordinary critical product file' => [StorageManager::CRITICAL, false, 'foreign_primary'],
            'validated knowledge bundle' => [StorageManager::CRITICAL, true, 'iran_primary'],
            'editor attachment' => [StorageManager::NON_CRITICAL, false, 'foreign_primary'],
            'unknown classifications default outside the knowledge bucket' => ['unknown', true, 'foreign_primary'],
        ];
    }
}