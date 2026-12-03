<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\Storage\StorageManager;
use PHPUnit\Framework\TestCase;

class StorageDrivePolicyTest extends TestCase
{
    #[DataProvider('drivePolicy')]
    public function test_only_validated_knowledge_bundles_use_the_iranian_drive(string $classification, bool $knowledgeBundle, string $expectedDrive): void
    {
        $this->assertSame($expectedDrive, StorageManager::driveForStoragePolicy($classification, $knowledgeBundle));
    }

    public static function drivePolicy(): array
    {
        return [
            'ordinary critical upload stays outside the knowledge bucket' => ['critical', false, 'foreign_primary'],
            'validated AI knowledge bundle uses Iran' => ['critical', true, 'iran_primary'],
            'non-critical upload cannot use Iran' => ['non_critical', true, 'foreign_primary'],
        ];
    }
}