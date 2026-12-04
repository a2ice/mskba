<?php

namespace Tests\Feature\Content;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CatalogPreviewCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalogs_support_private_count_only_responses(): void
    {
        config(['features.sports_sections.enabled' => true]);

        foreach ([
            'venues' => 'search',
            'teams.index' => 'q',
            'participants.index' => 'q',
            'events.index' => 'q',
            'leagues.index' => 'q',
            'tournaments.index' => 'query',
            'sports-sections.index' => 'q',
            'news.index' => 'q',
            'shop.index' => 'q',
        ] as $route => $search) {
            $response = $this->getJson(route($route, [
                $search => 'no-catalog-match-1199-zzzz',
                'fragment' => 'count',
            ]));
            $response->assertOk()->assertExactJson(['total' => 0]);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $response->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        }
    }
}
