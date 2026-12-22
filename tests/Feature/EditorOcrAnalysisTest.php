<?php

namespace Tests\Feature;

use App\Models\TypingDocument;
use App\Models\User;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class EditorOcrAnalysisTest extends TestCase
{
    use RefreshDatabase;

    public function test_analyze_transcribes_uploaded_image_and_records_completed_job(): void
    {
        Storage::fake('private');

        $user = User::create([
            'name' => 'OCR Test User',
            'mobile' => '09120000002',
            'email' => 'ocr-'.uniqid().'@example.test',
            'password' => 'secret-123',
            'is_verified' => true,
        ]);

        $ai = Mockery::mock(GeminiService::class);
        $ai->shouldReceive('transcribe')->andReturn([
            'rejected' => false,
            'page_count' => 1,
            'blocks' => [[
                'type' => 'paragraph',
                'text' => "خط اول\nخط دوم",
                'uncertain' => [],
            ]],
        ]);
        $this->app->instance(GeminiService::class, $ai);

        $upload = $this->actingAs($user)->postJson('/editor/upload', [
            'source' => UploadedFile::fake()->image('scan.jpg', 60, 60),
        ])->assertOk();

        $this->postJson('/editor/preflight/estimate')->assertOk();
        $this->postJson('/editor/preflight/accept', ['accept' => true])->assertOk();

        $this->postJson('/editor/analyze', [
            'path' => $upload->json('path'),
            'mime' => $upload->json('mime'),
            'source_name' => 'scan.jpg',
        ])->assertOk();

        $this->assertDatabaseHas('farast_ocr_jobs', [
            'user_id' => $user->id,
            'status' => 'completed',
        ]);

        $document = TypingDocument::where('user_id', $user->id)->latest('id')->first();
        $this->assertNotNull($document);
        $this->assertStringContainsString('خط اول', (string) $document->content);
    }
}
