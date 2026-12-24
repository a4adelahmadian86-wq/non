<?php

namespace Tests\Feature;

use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use App\Services\ProductPublicationReadiness;
use Tests\TestCase;

class ScanStatusDeliveryPolicyTest extends TestCase
{
    public function test_clean_is_always_accepted_and_legacy_only_for_product_download_delivery(): void
    {
        $readiness = app(ProductPublicationReadiness::class);
        $product = (new StoreProduct())->forceFill(['metadata' => []]);

        $this->assertFalse($readiness->hasManualStructuralScanOverride($product));
        $this->assertSame(['clean'], $readiness->acceptedScanStatuses($product));
        $this->assertSame(['clean', 'legacy'], $readiness->acceptedScanStatuses($product, true));
    }

    public function test_structural_status_requires_the_audited_manual_override(): void
    {
        $readiness = app(ProductPublicationReadiness::class);
        $product = (new StoreProduct())->forceFill(['metadata' => [
            'publication_workflow' => [
                'manual_structural_scan_override' => true,
                'manual_structural_scan_override_by' => 1,
                'manual_structural_scan_override_at' => '2026-01-01T00:00:00+00:00',
                'manual_structural_scan_override_reason' => 'مدیر بررسی کرده است',
            ],
        ]]);
        $plainProduct = (new StoreProduct())->forceFill(['metadata' => []]);

        $this->assertTrue($readiness->hasManualStructuralScanOverride($product));
        $this->assertContains('structural', $readiness->acceptedScanStatuses($product));
        $this->assertContains('structural', $readiness->acceptedScanStatuses($product, true));

        $activeStructural = (new StoreProductFile())->forceFill(['scan_status' => 'structural', 'is_active' => true]);
        $inactiveStructural = (new StoreProductFile())->forceFill(['scan_status' => 'structural', 'is_active' => false]);

        $this->assertTrue($readiness->isDeliverableFile($product, $activeStructural));
        $this->assertFalse($readiness->isDeliverableFile($product, $inactiveStructural));
        $this->assertFalse($readiness->isDeliverableFile($plainProduct, $activeStructural));
        $this->assertFalse($readiness->isDeliverableFile($product, null));
    }
}
