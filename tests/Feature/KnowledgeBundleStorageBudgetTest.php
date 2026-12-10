<?php

namespace Tests\Feature;

use App\Models\StorageManagedFile;
use App\Services\Storage\KnowledgeBundleBudgetExceeded;
use App\Services\Storage\KnowledgeBundleStorageBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class KnowledgeBundleStorageBudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::setDefaultDriver('array');
        config([
            'storage_management.knowledge.publication_budget.max_bundle_bytes' => 100,
            'storage_management.knowledge.publication_budget.max_monthly_bytes' => 200,
            'storage_management.knowledge.publication_budget.max_monthly_objects' => 3,
        ]);
    }

    public function test_writer_runs_when_bundle_and_monthly_budgets_allow_it(): void
    {
        $result = app(KnowledgeBundleStorageBudget::class)->store(50, fn () => ['managed_file_id' => 42]);

        $this->assertSame(['managed_file_id' => 42], $result);
    }

    public function test_bundle_over_individual_limit_is_rejected_before_writer_runs(): void
    {
        $writerCalled = false;

        try {
            app(KnowledgeBundleStorageBudget::class)->store(101, function () use (&$writerCalled): array {
                $writerCalled = true;
                return [];
            });
            $this->fail('An oversized bundle must be rejected.');
        } catch (KnowledgeBundleBudgetExceeded) {
            $this->assertFalse($writerCalled);
        }
    }

    public function test_monthly_byte_limit_is_enforced_using_registered_iran_knowledge_records(): void
    {
        $this->createKnowledgeRecord(160, 'ai-knowledge-bundle', 'iran_primary');
        $writerCalled = false;

        try {
            app(KnowledgeBundleStorageBudget::class)->store(50, function () use (&$writerCalled): array {
                $writerCalled = true;
                return [];
            });
            $this->fail('The monthly byte budget must be enforced.');
        } catch (KnowledgeBundleBudgetExceeded) {
            $this->assertFalse($writerCalled);
        }
    }

    public function test_monthly_object_limit_is_enforced_before_a_new_publication(): void
    {
        $this->createKnowledgeRecord(10, 'ai-knowledge-bundle', 'iran_primary');
        $this->createKnowledgeRecord(10, 'ai-knowledge-bundle', 'iran_primary');
        $this->createKnowledgeRecord(10, 'ai-knowledge-bundle', 'iran_primary');
        $writerCalled = false;

        try {
            app(KnowledgeBundleStorageBudget::class)->store(10, function () use (&$writerCalled): array {
                $writerCalled = true;
                return [];
            });
            $this->fail('The monthly object limit must be enforced.');
        } catch (KnowledgeBundleBudgetExceeded) {
            $this->assertFalse($writerCalled);
        }
    }

    public function test_other_drives_and_non_knowledge_files_do_not_consume_iran_knowledge_budget(): void
    {
        $this->createKnowledgeRecord(190, 'product-file', 'foreign_primary');
        $this->createKnowledgeRecord(190, 'ai-knowledge-bundle', 'foreign_primary');
        $this->createKnowledgeRecord(190, 'product-file', 'iran_primary');

        $result = app(KnowledgeBundleStorageBudget::class)->store(50, fn () => ['ok' => true]);

        $this->assertSame(['ok' => true], $result);
    }

    private function createKnowledgeRecord(int $bytes, string $module, string $drive): void
    {
        $key = $module.'/'.bin2hex(random_bytes(8)).'.json.gz';

        StorageManagedFile::create([
            'storage_volume_id' => null,
            'drive_key' => $drive,
            'file_key' => $key,
            'file_key_hash' => hash('sha256', $key),
            'original_name' => basename($key),
            'mime' => 'application/octet-stream',
            'size_bytes' => $bytes,
            'checksum' => hash('sha256', $key),
            'classification' => 'critical',
            'source_module' => $module,
            'source_type' => null,
            'source_id' => null,
            'product_id' => null,
            'visibility' => 'private',
            'status' => 'active',
            'metadata' => ['disk' => 'private'],
        ]);
    }
}
