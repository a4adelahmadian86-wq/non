<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use App\Services\Storage\StorageManager;
use PHPUnit\Framework\TestCase;

class StorageDrivePolicyTest extends TestCase
{
    #[DataProvider('drivePolicy')]
    public function test_drive_selection_keeps_private_critical_data_local_and_product_assets_off_arvan(string $classification, bool $knowledgeBundle, bool $productAsset, string $expectedDrive): void
    {
        $this->assertSame($expectedDrive, StorageManager::driveForStoragePolicy($classification, $knowledgeBundle, $productAsset));
    }

    public static function drivePolicy(): array
    {
        return [
            'private critical data stays local' => ['critical', false, false, 'local_private'],
            'product critical files use foreign drive' => ['critical', false, true, 'foreign_primary'],
            'public critical assets use foreign drive' => ['critical', false, true, 'foreign_primary'],
            'validated AI knowledge bundle uses Iran' => ['critical', true, false, 'iran_primary'],
            'non-critical upload uses foreign drive' => ['non_critical', false, false, 'foreign_primary'],
        ];
    }
}