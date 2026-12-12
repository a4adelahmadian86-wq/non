<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ProjectInterviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeIntentTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        $user = new User();
        $user->name = 'Homepage QA';
        $user->email = 'home-'.uniqid().'@example.test';
        $user->mobile = '09'.str_pad((string) random_int(100000000, 999999999), 9, '0');
        $user->password = bcrypt('secret123');
        $user->save();

        return $user;
    }

    public function test_homepage_is_renderable_and_exposes_three_primary_intents(): void
    {
        $response = $this->get('/');

        $heroArtwork = public_path('images/farast-home-workflow.webp');
        $heroFallbackArtwork = public_path('images/farast-home-hero.svg');
        $workspaceArtwork = public_path('images/farast-home-workspace.svg');
        $this->assertFileExists($workspaceArtwork);
        $this->assertGreaterThan(0, filesize($workspaceArtwork));
        $this->assertFileExists($heroArtwork);
        $this->assertGreaterThan(0, filesize($heroArtwork));
        $this->assertFileExists($heroFallbackArtwork);
        $this->assertGreaterThan(0, filesize($heroFallbackArtwork));

        foreach ([
            'farast-service-ocr.svg',
            'farast-service-voice.svg',
            'farast-service-edit.svg',
            'farast-service-export.svg',
        ] as $serviceArtwork) {
            $this->assertFileExists(public_path('images/'.$serviceArtwork));
            $this->assertGreaterThan(0, filesize(public_path('images/'.$serviceArtwork)));
        }

        $response->assertOk()
            ->assertSee('از فایل خام تا سند آماده')
            ->assertSee('برای کاری که همین امروز باید انجام دهید')
            ->assertSee('مقاله و پژوهش')
            ->assertSee('PDF و تصویر اسکن‌شده')
            ->assertSee('data-home-intent="file"', false)
            ->assertSee('امروز چه کاری را پیش می‌برید؟')
            ->assertSee('فایل دارم')
            ->assertSee('از صفر شروع می‌کنم')
            ->assertSee('دنبال یک سرویس هستم')
            ->assertSee('هنوز مطمئن نیستم')
            ->assertSee('فروشگاه محصولات دیجیتال')
            ->assertSee('خدمات هوشمند فراست')
            ->assertSee('دوره‌های آموزشی')
            ->assertSee('خروجی Word و PDF')
            ->assertSee('شروع کار با فایل')
            ->assertSee('ورود به فروشگاه')
            ->assertSee('homeStoreSearch', false)
            ->assertSee('name="q"', false)
            ->assertSee('جستجو در فروشگاه')
            ->assertSee('از انتخاب تا انجام کار')
            ->assertSee('قبل از شروع، تصویر روشنی داشته باشید')
            ->assertSee('هزینه پیش از تأیید')
            ->assertSee('ویترین مبتنی بر محصولات منتشرشده')
            ->assertSee('مرکز شفافیت')
            ->assertSee(route('pricing'), false)
            ->assertSee(route('privacy'), false)
            ->assertSee(route('refunds'), false)
            ->assertSee(route('trust'), false)
            ->assertSee('پاسخ چند پرسش کاربردی')
            ->assertSee('application/ld+json', false)
            ->assertSee('schema.org')
            ->assertSee('Organization')
            ->assertSee('og:title', false)
            ->assertSee('og:image', false)
            ->assertSee('farast-home-workflow.webp', false)
            ->assertSee('twitter:card', false)
            ->assertSee('summary_large_image', false)
            ->assertSee('name="description"', false)
            ->assertSee('home-hero-visual', false)
            ->assertSee('home-hero-art', false)
            ->assertSee('home-hero-picture', false)
            ->assertSee('farast-home-workspace.svg', false)
            ->assertSee('farast-home-hero.svg', false)
            ->assertSee('farast-public-topline', false)
            ->assertSee('farast-footer-compact', false)
            ->assertSee('مشاهده اطلاعات و وضعیت نمادها')
            ->assertSee('رفتن به محتوای اصلی')
            ->assertSee('شروع کار با فایل')
            ->assertDontSee('</script>ipt>', false);
    }

    public function test_homepage_service_cards_have_real_image_assets(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('home-service-card__image', false)
            ->assertSee('farast-service-ocr.svg', false)
            ->assertSee('farast-service-voice.svg', false)
            ->assertSee('farast-service-edit.svg', false)
            ->assertSee('farast-service-export.svg', false)
            ->assertSee('alt="نمایش سند تصویری و متن استخراج‌شده در فرایند OCR"', false)
            ->assertSee('alt="میکروفون و موج صدا برای تبدیل گفتار به متن"', false)
            ->assertSee('alt="نمایی از محیط ویرایش و قالب‌بندی یک سند دیجیتال"', false)
            ->assertSee('alt="نمایش سند و نسخه‌های آماده دریافت پس از تکمیل و ویرایش"', false)
            ->assertSee('loading="lazy" decoding="async"', false);

        foreach ([
            'farast-service-ocr.svg',
            'farast-service-voice.svg',
            'farast-service-edit.svg',
            'farast-service-export.svg',
        ] as $serviceArtwork) {
            $this->assertFileExists(public_path('images/'.$serviceArtwork));
            $this->assertGreaterThan(0, filesize(public_path('images/'.$serviceArtwork)));
        }
    }

    public function test_word_processor_project_intents_classify_and_suggest_templates(): void
    {
        $interview = app(ProjectInterviewService::class);

        $article = $interview->buildContext([
            'project_type' => 'typing',
            'workflow' => 'manual',
            'template' => 'academic_typing',
        ]);

        $this->assertSame('word_processor', $article['application']);
        $this->assertSame('academic_typing', $article['template']);

        $handwritten = $interview->buildContext([
            'project_type' => 'typing',
            'workflow' => 'source_file',
            'source_type' => 'handwritten',
        ]);

        $this->assertSame('word_processor', $handwritten['application']);
        $this->assertSame('source_file', $handwritten['workflow']);
        $this->assertContains('ocr', $handwritten['required_capabilities']);
        $this->assertContains('handwriting.ocr', $handwritten['required_capabilities']);
    }

    public function test_authenticated_project_creation_routes_to_word_processor(): void
    {
        $user = $this->user();

        $response = $this->actingAs($user)->postJson('/projects', [
            'project_type' => 'typing',
            'workflow' => 'manual',
            'template' => 'official_document',
            'language' => 'fa',
            'estimated_pages' => 1,
        ]);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('context.application', 'word_processor')
            ->assertJsonPath('context.workflow', 'manual')
            ->assertJsonPath('context.template', 'official_document');

        $this->assertDatabaseHas('farast_projects', [
            'id' => $response->json('project_id'),
            'project_type' => 'typing',
            'workflow' => 'manual',
            'template_code' => 'official_document',
        ]);
    }

    public function test_progressive_interview_does_not_require_unrelated_answers(): void
    {
        $interview = app(ProjectInterviewService::class);

        $this->assertSame('workflow', $interview->nextQuestion(['project_type' => 'typing'])['key']);
        $this->assertSame('source_type', $interview->nextQuestion([
            'project_type' => 'typing',
            'workflow' => 'source_file',
        ])['key']);
        $this->assertSame('template', $interview->nextQuestion([
            'project_type' => 'typing',
            'workflow' => 'manual',
        ])['key']);
        $this->assertNull($interview->nextQuestion([
            'project_type' => 'typing',
            'workflow' => 'manual',
            'template' => 'simple_typing',
        ]));
    }
}
