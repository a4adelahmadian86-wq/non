<?php

namespace Tests\Unit;

use App\Models\StoreCourseLiveSession;
use App\Models\User;
use App\Services\Live\LiveKitTokenService;
use Tests\TestCase;

class LiveKitTokenServiceTest extends TestCase
{
    public function test_it_issues_a_short_lived_room_scoped_token_without_exposing_the_secret(): void
    {
        config([
            'services.livekit.enabled' => true,
            'services.livekit.url' => 'wss://example.livekit.cloud',
            'services.livekit.api_key' => 'test-key',
            'services.livekit.api_secret' => 'test-secret-that-is-never-returned',
            'services.livekit.token_ttl_seconds' => 240,
        ]);

        $session = new StoreCourseLiveSession();
        $session->id = 42;
        $user = new User();
        $user->id = 7;
        $user->name = 'Learner';

        $result = app(LiveKitTokenService::class)->issue($session, $user, true);
        $parts = explode('.', $result['token']);
        $this->assertCount(3, $parts);
        $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('test-key', $claims['iss']);
        $this->assertMatchesRegularExpression('/^p_[a-f0-9]{32}$/', $claims['sub']);
        $this->assertSame('farast-course-live-42', $claims['video']['room']);
        $this->assertTrue($claims['video']['roomJoin']);
        $this->assertTrue($claims['video']['canPublish']);
        $this->assertTrue($claims['video']['roomAdmin']);
        $this->assertSame(['camera', 'microphone', 'screen_share', 'screen_share_audio'], $claims['video']['canPublishSources']);
        $this->assertSame('instructor', json_decode($claims['metadata'], true, 512, JSON_THROW_ON_ERROR)['role']);
        $this->assertSame('مدرس', $claims['name']);
        $this->assertLessThanOrEqual(240, $claims['exp'] - $claims['iat']);
        $this->assertSame('wss://example.livekit.cloud', $result['url']);
        $signedContent = $parts[0] . '.' . $parts[1];
        $expectedSignature = rtrim(strtr(base64_encode(hash_hmac('sha256', $signedContent, 'test-secret-that-is-never-returned', true)), '+/', '-_'), '=');
        $this->assertSame($expectedSignature, $parts[2]);
        $this->assertStringNotContainsString('test-secret-that-is-never-returned', json_encode($result));

        $readOnly = app(LiveKitTokenService::class)->issue($session, $user, false);
        $readOnlyClaims = json_decode(base64_decode(strtr(explode('.', $readOnly['token'])[1], '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($readOnlyClaims['video']['canPublish']);
        $this->assertTrue($readOnlyClaims['video']['canPublishData']);
        $this->assertFalse($readOnlyClaims['video']['roomAdmin']);
        $this->assertSame(['camera', 'microphone'], $readOnlyClaims['video']['canPublishSources']);
        $this->assertSame('learner', json_decode($readOnlyClaims['metadata'], true, 512, JSON_THROW_ON_ERROR)['role']);
        $this->assertSame('فراگیر', $readOnlyClaims['name']);
        $this->assertFalse($readOnlyClaims['video']['canUpdateOwnMetadata']);
    }

    public function test_it_fails_closed_when_provider_is_not_configured(): void
    {
        config(['services.livekit.enabled' => false]);

        $session = new StoreCourseLiveSession();
        $session->id = 42;
        $user = new User();
        $user->id = 7;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('live_video_provider_unavailable');

        app(LiveKitTokenService::class)->issue($session, $user, true);
    }
}
