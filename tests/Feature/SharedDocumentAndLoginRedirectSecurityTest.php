<?php

namespace Tests\Feature;

use App\Models\FarastDocument;
use App\Models\User;
use App\Services\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SharedDocumentAndLoginRedirectSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(AuthorizationService::class)->syncDefaults();
    }

    public function test_shared_document_page_neutralises_script_and_event_handlers(): void
    {
        $owner = $this->makeUser();
        $document = FarastDocument::create([
            'user_id' => $owner->id,
            'title' => 'Poisoned legacy document',
            'content' => '<p>Hello <strong>world</strong></p>'
                .'<script>alert(1)</script>'
                .'<img src="x" onerror="alert(2)">'
                .'<a href="javascript:alert(3)">link</a>'
                .'<!-- comment -->'
                .'<svg onload="alert(4)"></svg>',
            'status' => 'active',
            'is_favorite' => false,
        ]);
        $token = Str::random(48);
        DB::table('farast_document_shares')->insert([
            'document_id' => $document->id,
            'owner_id' => $owner->id,
            'token' => $token,
            'permission' => 'view',
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->get('/shared/documents/'.$token)
            ->assertOk()
            ->assertSee('<p>Hello <strong>world</strong></p>', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('onerror', false)
            ->assertDontSee('javascript:', false)
            ->assertDontSee('onload', false)
            ->assertDontSee('<!-- comment -->', false)
            ->assertSee('data-reader-root', false)
            ->assertSee('farast-reader-lesson-document', false)
            ->assertSee('/js/farast-reader.js', false);
    }

    public function test_workspace_document_save_stores_sanitized_html(): void
    {
        $owner = $this->makeUser();

        $this->actingAs($owner)
            ->post(route('platform.documents.create'), [
                'title' => 'Attack doc',
                'content' => '<p>Hi</p><script>alert(1)</script><img src="x" onerror="alert(2)">',
            ])
            ->assertRedirect(route('platform.documents'));

        $document = FarastDocument::where('user_id', $owner->id)->where('title', 'Attack doc')->firstOrFail();
        $this->assertStringContainsString('<p>Hi</p>', $document->content);
        $this->assertStringNotContainsString('<script>', $document->content);
        $this->assertStringNotContainsString('onerror', $document->content);

        $version = DB::table('farast_document_versions')->where('document_id', $document->id)->first();
        $this->assertNotNull($version);
        $this->assertStringNotContainsString('<script>', (string) $version->content);

        $this->actingAs($owner)
            ->post(route('platform.documents.update', $document->id), [
                'title' => 'Attack doc',
                'content' => '<p>Two</p><svg onload="alert(1)"></svg>',
            ])
            ->assertRedirect();

        $document->refresh();
        $this->assertStringContainsString('<p>Two</p>', $document->content);
        $this->assertStringNotContainsString('<svg', $document->content);
        $this->assertStringNotContainsString('onload', $document->content);
    }

    public function test_login_continue_rejects_external_and_protocol_relative_urls(): void
    {
        foreach ([
            'https://evil.example/phish',
            'http://evil.example/phish',
            '//evil.example/phish',
            '%2f%2fevil.example/phish',
            '/\\evil.example/phish',
            'javascript:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            'evil.example/phish',
        ] as $bad) {
            $this->get('/login?continue='.urlencode($bad))
                ->assertOk()
                ->assertSessionMissing('url.intended')
                ->assertDontSee('upload-continue', false);
        }
    }

    public function test_login_continue_accepts_same_site_paths(): void
    {
        foreach (['/dashboard', '/admin/store/create', '/editor', '/projects/new?step=2'] as $good) {
            $this->get('/login?continue='.urlencode($good))
                ->assertOk()
                ->assertSessionHas('url.intended', $good)
                ->assertSee('upload-continue', false);
        }

        $this->get('/login?redirect='.urlencode('/wallet'))
            ->assertOk()
            ->assertSessionHas('url.intended', '/wallet');
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Security Test User',
            'email' => 'workspace-'.Str::uuid().'@example.test',
            'mobile' => '09'.random_int(100000000, 999999999),
            'password' => 'secret',
            'role' => User::ROLE_EMPLOYEE,
            'is_verified' => true,
        ]);
    }
}
