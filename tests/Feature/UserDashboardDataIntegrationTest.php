<?php

namespace Tests\Feature;

use App\Models\FarastDocument;
use App\Models\FarastProject;
use App\Models\Ticket;
use App\Models\TypingDocument;
use App\Models\User;
use App\Models\Wallet;
use App\Services\NotificationService;
use App\Services\AuthorizationService;
use App\Services\DashboardNavigationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserDashboardDataIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_connects_owned_documents_projects_wallet_tickets_and_notifications(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $linkedWorkspaceDocument = FarastDocument::create([
            'user_id' => $user->id,
            'title' => 'Linked canonical document',
            'content' => '<p>owned</p>',
            'status' => 'active',
            'is_favorite' => false,
        ]);

        for ($i = 1; $i <= 10; $i++) {
            TypingDocument::create([
                'user_id' => $user->id,
                'title' => 'Editor document '.$i,
                'content' => '',
                'page_count' => 1,
                'word_count' => 0,
                'status' => 'draft',
                'price_rials' => 0,
            ]);
        }

        $editorDocument = TypingDocument::create([
            'user_id' => $user->id,
            'farast_document_id' => $linkedWorkspaceDocument->id,
            'title' => 'My editor document',
            'content' => '',
            'page_count' => 3,
            'word_count' => 20,
            'status' => 'draft',
            'price_rials' => 0,
        ]);

        $workspaceOnlyDocument = FarastDocument::create([
            'user_id' => $user->id,
            'title' => 'Workspace-only document',
            'content' => '<p>workspace</p>',
            'status' => 'active',
            'is_favorite' => true,
        ]);

        TypingDocument::create([
            'user_id' => $otherUser->id,
            'title' => 'Another user private document',
            'content' => '',
            'page_count' => 1,
            'word_count' => 0,
            'status' => 'draft',
            'price_rials' => 0,
        ]);

        FarastProject::create([
            'user_id' => $user->id,
            'name' => 'My active project',
            'project_type' => 'document',
            'status' => 'active',
            'estimated_pages' => 12,
            'used_pages' => 4,
        ]);

        Wallet::create(['user_id' => $user->id, 'balance_rials' => 125000]);
        Ticket::create([
            'user_id' => $user->id,
            'subject' => 'Need help',
            'status' => 'open',
            'priority' => 'normal',
        ]);
        app(NotificationService::class)->push($user->id, 'ticket_reply', 'پاسخ جدید', 'پیام پشتیبانی');

        $response = $this->actingAs($user)->get('/dashboard')->assertOk();

        $response->assertViewHas('documents', function ($documents) {
            return $documents->perPage() === 8 && $documents->total() === 11;
        });
        $response->assertViewHas('workspaceDocuments', function ($documents) use ($workspaceOnlyDocument, $linkedWorkspaceDocument) {
            return $documents->pluck('id')->all() === [$workspaceOnlyDocument->id]
                && ! $documents->contains('id', $linkedWorkspaceDocument->id);
        });
        $response->assertViewHas('documentTotal', 12);
        $response->assertViewHas('projectTotal', 1);
        $response->assertViewHas('openTicketCount', 1);
        $response->assertViewHas('walletBalance', 125000);
        $response->assertViewHas('unreadNotificationCount', 1);

        $response->assertSee(route('editor', ['document' => $editorDocument->id]), false)
            ->assertSee(route('platform.documents'), false)
            ->assertSee('My editor document')
            ->assertSee('Workspace-only document')
            ->assertDontSee('Another user private document');
    }

    public function test_dashboard_document_pagination_is_scoped_to_the_authenticated_user(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        for ($i = 1; $i <= 10; $i++) {
            TypingDocument::create([
                'user_id' => $user->id,
                'title' => 'Owned document '.$i,
                'content' => '',
                'page_count' => 1,
                'word_count' => 0,
                'status' => 'draft',
                'price_rials' => 0,
            ]);
        }

        TypingDocument::create([
            'user_id' => $otherUser->id,
            'title' => 'Private foreign document',
            'content' => '',
            'page_count' => 1,
            'word_count' => 0,
            'status' => 'draft',
            'price_rials' => 0,
        ]);

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertViewHas('documents', fn ($documents) => $documents->total() === 10 && $documents->count() === 8)
            ->assertDontSee('Private foreign document');
    }

    public function test_dashboard_draft_filter_returns_only_draft_documents(): void
    {
        $user = User::factory()->create();

        TypingDocument::create([
            'user_id' => $user->id,
            'title' => 'Draft only',
            'content' => '',
            'page_count' => 1,
            'word_count' => 0,
            'status' => 'draft',
            'price_rials' => 0,
        ]);

        TypingDocument::create([
            'user_id' => $user->id,
            'title' => 'Completed document',
            'content' => '',
            'page_count' => 1,
            'word_count' => 0,
            'status' => 'completed',
            'price_rials' => 0,
        ]);

        FarastDocument::create([
            'user_id' => $user->id,
            'title' => 'Non-draft workspace document',
            'content' => '<p>Workspace content</p>',
            'status' => 'active',
            'is_favorite' => false,
        ]);

        $this->actingAs($user)
            ->get('/dashboard?status=draft')
            ->assertOk()
            ->assertViewHas('documentStatusFilter', true)
            ->assertViewHas('documents', fn ($documents) => $documents->total() === 1)
            ->assertSee('Draft only')
            ->assertDontSee('Completed document')
            ->assertDontSee('Non-draft workspace document')
            ->assertDontSee('اسناد فضای کاری');
    }

    public function test_dashboard_hides_document_data_when_the_view_permission_is_denied(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        TypingDocument::create([
            'user_id' => $user->id,
            'title' => 'Private editor document',
            'content' => '',
            'page_count' => 1,
            'word_count' => 0,
            'status' => 'draft',
            'price_rials' => 0,
        ]);
        FarastDocument::create([
            'user_id' => $user->id,
            'title' => 'Private workspace document',
            'content' => '<p>private</p>',
            'status' => 'active',
            'is_favorite' => false,
        ]);

        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();
        $authorization->grantDirectPermission($admin, $user, 'documents.view', 'deny', 'own');

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertViewHas('canViewDocuments', false)
            ->assertViewHas('documents', fn ($documents) => $documents->total() === 0)
            ->assertViewHas('workspaceDocuments', fn ($documents) => $documents->isEmpty())
            ->assertViewHas('documentTotal', 0)
            ->assertDontSee('Private editor document')
            ->assertDontSee('Private workspace document')
            ->assertDontSee(route('platform.documents'), false);

        $navigationKeys = collect(app(DashboardNavigationService::class)->authorizedFor($user))
            ->flatMap(fn (array $group) => $group['items'] ?? [])
            ->pluck('key')
            ->all();
        $this->assertNotContains('workspace.recent', $navigationKeys);
        $this->assertNotContains('documents.mine', $navigationKeys);
        $this->assertNotContains('documents.folders', $navigationKeys);
        $this->assertNotContains('documents.shared', $navigationKeys);
        $this->assertNotContains('documents.deleted', $navigationKeys);

        $this->get('/workspace/documents')->assertForbidden();
    }

}
