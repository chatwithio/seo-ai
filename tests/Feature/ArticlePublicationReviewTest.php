<?php

namespace Tests\Feature;

use App\Models\AiPrompt;
use App\Models\PublishingSetting;
use App\Models\SeoContentDraft;
use App\Models\User;
use App\Services\ContentPublishingService;
use App\Services\LlmContentService;
use App\Services\SeoContentGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ArticlePublicationReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_optional_suggestions_allow_delivery_with_a_saved_legacy_review_prompt(): void
    {
        $draft = $this->draft();
        AiPrompt::create([
            'prompt_key' => 'review_content',
            'name' => 'Previous review prompt',
            'system_prompt' => 'Reject drafts with long meta titles.',
            'user_prompt' => 'Review {draft}',
            'output_format' => json_encode(['type' => 'object', 'properties' => ['is_approved' => ['type' => 'boolean']]]),
        ]);
        $this->mock(LlmContentService::class)->shouldReceive('call')->once()->withArgs(
            fn (array $prompt) => str_contains($prompt['system_prompt'], 'Reject drafts with long meta titles.')
                && str_contains($prompt['system_prompt'], 'override conflicting approval criteria')
                && str_contains($prompt['user_prompt'], 'Requested article language: Spanish')
                && isset($prompt['output_format']['properties']['blocking_issues'])
                && ! isset($prompt['output_format']['properties']['is_approved'])
        )->andReturn('{"score":50,"improvements":["Shorten the meta title"],"blocking_issues":[]}');
        Http::preventStrayRequests();
        Http::fake(['https://example.com/webhook' => Http::response(['url' => 'https://example.com/article'])]);

        app(SeoContentGenerationService::class)->reviewDraft($draft);

        $this->assertSame('approved', $draft->fresh()->status);
        $this->assertSame(['Shorten the meta title'], $draft->fresh()->quality_checks['improvements']);
        $this->assertSame(['general_webhook'], app(ContentPublishingService::class)->publishAutomatically($draft)['succeeded']);
        Http::assertSentCount(1);
    }

    public function test_an_explicit_blocker_holds_the_article_and_records_the_reason(): void
    {
        $draft = $this->draft();
        $this->mock(LlmContentService::class)->shouldReceive('call')->once()
            ->andReturn('{"score":95,"improvements":[],"blocking_issues":["The article contains a [PRICE] placeholder."]}');
        Http::preventStrayRequests();
        Http::fake();

        app(SeoContentGenerationService::class)->reviewDraft($draft);

        $this->assertSame('needs_review', $draft->fresh()->status);
        $this->assertSame(['The article contains a [PRICE] placeholder.'], $draft->fresh()->quality_checks['blocking_issues']);
        $this->assertSame([], app(ContentPublishingService::class)->publishAutomatically($draft)['attempted']);
        Http::assertNothingSent();
    }

    public function test_a_missing_blocker_list_cannot_approve_a_draft(): void
    {
        $draft = $this->draft();
        $this->mock(LlmContentService::class)->shouldReceive('call')->once()->andReturn('{"is_approved":true}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AI review returned no valid publication decision.');

        app(SeoContentGenerationService::class)->reviewDraft($draft);
    }

    private function draft(): SeoContentDraft
    {
        $user = User::factory()->create();
        PublishingSetting::updateOrCreate(['user_id' => $user->id], [
            'auto_publish_enabled' => true,
            'general_webhook_enabled' => true,
            'general_webhook_url' => 'https://example.com/webhook',
        ]);

        return SeoContentDraft::create([
            'user_id' => $user->id,
            'title' => 'Prueba editorial',
            'html' => '<p>Contenido de prueba.</p>',
            'language' => 'Spanish',
            'status' => 'draft',
        ]);
    }
}
