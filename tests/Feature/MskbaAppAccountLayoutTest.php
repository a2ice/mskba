<?php

namespace Tests\Feature;

use App\Modules\Identity\Domain\Models\User;
use App\Presentation\Theming\ThemeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

final class MskbaAppAccountLayoutTest extends TestCase
{
    use RefreshDatabase;

    private string $previousTheme;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousTheme = config('themes.active');
        config()->set('themes.active', 'mskba_app');
        app()->forgetInstance(ThemeResolver::class);
        View::replaceNamespace('theme', resource_path('themes/mskba_app/views'));
    }

    protected function tearDown(): void
    {
        config()->set('themes.active', $this->previousTheme);
        View::replaceNamespace('theme', resource_path('themes/'.$this->previousTheme.'/views'));
        app()->forgetInstance(ThemeResolver::class);

        parent::tearDown();
    }

    public function test_account_onboarding_uses_full_width_main_and_section_scoped_inner(): void
    {
        $user = User::factory()->create([
            'personal_data_distribution_required_at' => now(),
        ]);

        $response = $this->actingAs($user)->get(route('account.privacy.distribution'));

        $response->assertOk()
            ->assertSee('id="mskba-app" class="app-shell"', false)
            ->assertDontSee('id="mskba-app" class="app-shell container"', false)
            ->assertSee('class="app-account-section"', false)
            ->assertSee('class="container app-account-section__inner"', false)
            ->assertSee('data-privacy-onboarding-shell', false)
            ->assertDontSee('class="app-account-layout__aside"', false)
            ->assertDontSee('aria-label="Навигация аккаунта"', false)
            ->assertSee('Остался последний шаг регистрации')
            ->assertSee('Завершить регистрацию');

        $this->assertSame(1, substr_count($response->getContent(), '<main '));
    }

    public function test_account_heading_is_full_width_above_sidebar_and_profile_media_share_one_panel(): void
    {
        $user = User::factory()->create();
        $user->createProfile(['first_name' => 'Fixture']);
        $html = $this->actingAs($user)->get(route('account.profile'))->assertOk()->getContent();

        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " app-account-section__heading ")]//h1[text()="Общие данные"]')->length);
        $this->assertSame(1, $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " app-account-layout ")]/aside')->length);
        $headingPos = strpos($html, 'class="app-account-section__heading"');
        $sidebarPos = strpos($html, 'class="app-account-layout__aside"');
        $contentPos = strpos($html, 'class="app-account-layout__content"');
        $this->assertNotFalse($headingPos);
        $this->assertNotFalse($sidebarPos);
        $this->assertNotFalse($contentPos);
        $this->assertLessThan($sidebarPos, $headingPos);
        $this->assertLessThan($contentPos, $sidebarPos);

        $this->assertSame(1, $xpath->query('//section[@aria-labelledby="app-profile-photo-heading"]')->length);
        $this->assertSame(1, $xpath->query('//section[@aria-labelledby="app-profile-photo-heading"]//details[contains(@class,"app-profile__banner") and not(@open)]//*[@data-entity-banner-editor]')->length);
        $this->assertSame(0, $xpath->query('//section[@aria-labelledby="app-profile-address-heading"]')->length);
        $this->assertSame(1, $xpath->query('//section[@aria-labelledby="app-profile-personal-heading"]')->length);

        $settings = new \DOMDocument;
        @$settings->loadHTML($this->get(route('account.settings'))->assertOk()->getContent());
        $settingsXpath = new \DOMXPath($settings);
        $this->assertSame(1, $settingsXpath->query('//section[@aria-labelledby="app-profile-address-heading"]')->length);
        $this->assertSame(1, $settingsXpath->query('//section[@aria-labelledby="app-profile-address-heading" and following::section[@aria-labelledby="basic-settings-heading"]]')->length);
        $stack = $settingsXpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " app-panel-stack ") and @data-account-profile]')->item(0);
        $this->assertNotNull($stack);
        $panels = $settingsXpath->query('./section[contains(concat(" ", normalize-space(@class), " "), " panel ")]', $stack);
        $this->assertSame(6, $panels->length);
        $this->assertSame('app-profile-address-heading', $panels->item(0)->getAttribute('aria-labelledby'));
        $this->assertSame('basic-settings-heading', $panels->item(1)->getAttribute('aria-labelledby'));

    }

    public function test_all_standard_account_headings_are_outside_sidebar_grid(): void
    {
        $user = User::factory()->create();
        foreach (['account', 'account.profile', 'account.roles', 'account.notifications', 'account.contacts', 'account.settings'] as $route) {
            $html = $this->actingAs($user)->get(route($route))->assertOk()->getContent();
            $this->assertStringContainsString('class="app-account-section__heading"', $html, $route);
            $this->assertLessThan(
                strpos($html, 'class="app-account-layout"'),
                strpos($html, 'class="app-account-section__heading"'),
                $route,
            );
        }
    }

    public function test_account_intro_is_a_card_above_content_but_below_full_width_heading(): void
    {
        $user = User::factory()->create();
        foreach (['account', 'account.profile', 'account.roles', 'account.notifications'] as $routeName) {
            $html = $this->actingAs($user)->get(route($routeName))->assertOk()->getContent();
            $document = new \DOMDocument;
            @$document->loadHTML($html);
            $xpath = new \DOMXPath($document);

            $this->assertSame(1, $xpath->query('//div[contains(@class,"app-account-section__heading")]//h1')->length, $routeName);
            $this->assertSame(0, $xpath->query('//div[contains(@class,"app-account-section__heading")]//p')->length, $routeName);
            $this->assertSame(1, $xpath->query('//div[contains(@class,"app-account-layout__content")]/section[contains(@class,"app-account-intro") and contains(@class,"panel")]')->length, $routeName);
            $this->assertSame(1, $xpath->query('//div[contains(@class,"app-account-layout__content")]/*[1][contains(@class,"app-account-intro")]')->length, $routeName);
            $intro = $xpath->query('//section[contains(@class,"app-account-intro")]/p')->item(0);
            $this->assertNotNull($intro);
            $this->assertNotSame('', trim($intro->textContent));
        }
    }

    public function test_profile_intro_links_nickname_to_general_settings_in_new_tab(): void
    {
        $user = User::factory()->create();
        $html = $this->actingAs($user)->get(route('account.profile'))->assertOk()->getContent();
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $link = $xpath->query('//section[contains(@class,"app-account-intro")]/p/a')->item(0);
        $this->assertNotNull($link);
        $this->assertSame(route('account.settings').'#app-profile-address-heading', $link->getAttribute('href'));
        $this->assertSame('_blank', $link->getAttribute('target'));
        $this->assertStringContainsString('noopener', $link->getAttribute('rel'));
    }

    public function test_other_pages_keep_section_level_container_without_main_container(): void
    {
        foreach (['login', 'register'] as $name) {
            $this->get(route($name))
                ->assertOk()
                ->assertSee('id="mskba-app" class="app-shell"', false)
                ->assertSee('class="container"', false)
                ->assertDontSee('id="mskba-app" class="app-shell container"', false);
        }
    }

    public function test_public_legal_document_stays_inside_its_own_section_container(): void
    {
        $this->get(route('personal-data.distribution-consent'))
            ->assertOk()
            ->assertSee('privacy-onboarding__legal')
            ->assertSee('class="container"', false)
            ->assertSee('6. Отдельность согласия');
    }
}
