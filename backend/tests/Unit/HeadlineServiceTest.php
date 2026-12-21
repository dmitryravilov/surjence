<?php

namespace Tests\Unit;

use App\Models\Theme;
use App\Services\HeadlineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HeadlineServiceTest extends TestCase
{
    use RefreshDatabase;

    private HeadlineService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new HeadlineService(goServiceUrl: 'http://go-service:8080', goServiceToken: 'test-token');
    }

    public function test_service_caches_headlines(): void
    {
        Theme::factory()->create(['name' => 'General']);

        $mockResponse = [
            'headlines' => [
                [
                    'hash' => 'test-hash-1',
                    'title' => 'Test Headline',
                    'source' => 'Test Source',
                    'url' => 'https://example.com',
                    'description' => 'Test description',
                    'publishedAt' => now()->toIso8601String(),
                    'sentiment' => 'neutral',
                    'sentimentScore' => 0,
                    'keywords' => ['test'],
                ],
            ],
        ];

        Http::fake([
            'go-service:8080/api/v1/headlines/raw' => Http::response($mockResponse, 200),
        ]);

        Cache::flush();

        $result1 = $this->service->fetchAndProcessHeadlines();
        $result2 = $this->service->fetchAndProcessHeadlines();

        $this->assertCount(1, $result1);
        $this->assertCount(1, $result2);

        // Second call should use cache, so only one HTTP request
        Http::assertSentCount(1);
    }

    public function test_service_creates_headline_in_database(): void
    {
        Theme::factory()->create(['name' => 'General']);

        $mockResponse = [
            'headlines' => [
                [
                    'hash' => 'unique-hash-123',
                    'title' => 'New Headline',
                    'source' => 'Test Source',
                    'url' => 'https://example.com/article',
                    'description' => 'Article description',
                    'publishedAt' => now()->toIso8601String(),
                    'sentiment' => 'positive',
                    'sentimentScore' => 0.5,
                    'keywords' => ['news', 'test'],
                ],
            ],
        ];

        Http::fake([
            'go-service:8080/api/v1/headlines/raw' => Http::response($mockResponse, 200),
        ]);

        Cache::flush();

        $this->service->fetchAndProcessHeadlines();

        $this->assertDatabaseHas('headlines', [
            'hash' => 'unique-hash-123',
            'title' => 'New Headline',
        ]);
    }

    public function test_failed_fetch_is_not_cached_and_invalid_rows_are_skipped(): void
    {
        Theme::factory()->create(['name' => 'General']);
        Cache::flush();

        Http::fake([
            'go-service:8080/api/v1/headlines/raw' => Http::sequence()
                ->push(['error' => 'down'], 503)
                ->push([
                    'headlines' => [
                        ['hash' => '', 'title' => 'Missing hash', 'url' => 'https://example.com/a'],
                        ['hash' => 'javascript', 'title' => 'Bad link', 'url' => 'javascript:alert(1)'],
                        [
                            'hash' => 'kept',
                            'title' => 'Kept',
                            'source' => 'Source',
                            'url' => 'https://example.com/kept',
                            'sentiment' => 'neutral',
                            'keywords' => [],
                        ],
                    ],
                ], 200),
        ]);

        $this->assertSame([], $this->service->fetchAndProcessHeadlines());
        $this->assertFalse(Cache::has('headlines:daily:'.now()->format('Y-m-d')));

        $result = $this->service->fetchAndProcessHeadlines();

        $this->assertCount(1, $result);
        $this->assertSame('Kept', $result[0]['title']);
        $this->assertSame(1, \App\Models\Headline::query()->count());
    }

    public function test_a_bad_date_does_not_drop_the_edition(): void
    {
        Theme::factory()->create(['name' => 'General']);
        Cache::flush();

        Http::fake([
            'go-service:8080/api/v1/headlines/raw' => Http::response([
                'headlines' => [[
                    'hash' => 'dated',
                    'title' => 'Dated',
                    'source' => 'Source',
                    'url' => 'https://example.com/dated',
                    'publishedAt' => 'not-a-date',
                    'sentiment' => 'neutral',
                    'keywords' => [],
                ]],
            ], 200),
        ]);

        $result = $this->service->fetchAndProcessHeadlines();

        $this->assertCount(1, $result);
        $this->assertNotNull($result[0]['published_at']);
    }

    public function test_an_empty_edition_is_not_fetched_on_every_refresh(): void
    {
        Cache::flush();
        Http::fake([
            'go-service:8080/api/v1/headlines/raw' => Http::response(['headlines' => []], 200),
        ]);

        $this->assertSame([], $this->service->fetchAndProcessHeadlines());
        $this->assertSame([], $this->service->fetchAndProcessHeadlines());

        Http::assertSentCount(1);
        $this->assertFalse(Cache::has('headlines:daily:'.now()->format('Y-m-d')));
    }
}
