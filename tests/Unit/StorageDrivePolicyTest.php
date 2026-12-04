<?php

namespace Tests\Unit;

use App\Services\Storage\StorageManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StorageDrivePolicyTest extends TestCase
{
    #[DataProvider('drivePolicy')]
    public function test_drive_selection_requires_a_validated_knowledge_bundle(string $classification, bool $knowledgeBundle, bool $productAsset, string $expectedDrive): void
    {
        $this->assertSame($expectedDrive, StorageManager::driveForStoragePolicy($classification, $knowledgeBundle, $productAsset));
    }

    public static function drivePolicy(): array
    {
        return [
            'validated knowledge bundle uses Iran' => ['critical', true, false, 'iran_primary'],
            'private critical non-product stays local' => ['critical', false, false, 'local_private'],
            'product assets stay outside Iran' => ['critical', false, true, 'foreign_primary'],
            'non-critical data stays outside Iran' => ['non_critical', false, false, 'foreign_primary'],
        ];
    }
}