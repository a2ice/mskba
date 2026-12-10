<?php

use App\Http\Controllers\Backoffice\OpenApiDocumentController;
use App\Modules\Acquisition\Presentation\Http\Controllers\ReferralEntryController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminAcquisitionController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminContentController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminEventsController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminPageSeoController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminProfileChangeRequestsController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminSettingsController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminTeamsController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminTelegramChatsController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminUsersController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminVenueDuplicatesController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminVenueOwnershipClaimsController;
use App\Modules\Admin\Presentation\Http\Controllers\AdminVenuesController;
use App\Modules\Ai\Presentation\Http\Controllers\PlayerCharacterGenerationImageController;
use App\Modules\Ai\Presentation\Http\Controllers\PlayerCharacterGenerationStatusController;
use App\Modules\Audit\Presentation\Http\Controllers\AdminAuditController;
use App\Modules\Contact\Presentation\Http\Controllers\EmulateSocialContactController;
use App\Modules\Content\Application\Services\PageBuilderRenderer;
use App\Modules\Content\Presentation\Http\Controllers\NewsController;
use App\Modules\Content\Presentation\Http\Controllers\SeoSitemapController;
use App\Modules\Content\Presentation\Http\PageBuilderController;
use App\Modules\Content\Presentation\Http\PageBuilderScriptController;
use App\Modules\Contract\Presentation\Http\Controllers\AccountContractsWorkspaceController;
use App\Modules\Contract\Presentation\Http\Controllers\AccountVenueContractCaseController;
use App\Modules\Contract\Presentation\Http\Controllers\BackofficeContractVerificationController;
use App\Modules\Contract\Presentation\Http\Controllers\ContractEvidenceController;
use App\Modules\Contract\Presentation\Http\Controllers\ContractTemplateController;
use App\Modules\Contract\Presentation\Http\Controllers\EntityContractController;
use App\Modules\Coordination\Presentation\Http\Controllers\CoordinationController;
use App\Modules\Coordination\Presentation\Http\Controllers\VenueBookingAttendanceController;
use App\Modules\Coordination\Presentation\Http\Controllers\VenueRentalCoordinationController;
use App\Modules\Dashboard\Presentation\Http\Controllers\AccountDashboardRefreshController;
use App\Modules\Dashboard\Presentation\Http\Controllers\AccountDashboardWidgetDataController;
use App\Modules\Dashboard\Presentation\Http\Controllers\AccountDashboardPreferencesController;
use App\Modules\Dashboard\Presentation\Http\Controllers\AdminAccountDashboardController;
use App\Modules\Event\Presentation\Http\Controllers\AccountMyGamesController;
use App\Modules\Event\Presentation\Http\Controllers\EventController;
use App\Modules\Event\Presentation\Http\Controllers\EventVenueBookingController;
use App\Modules\Event\Presentation\Http\Controllers\EventVenueInterestConversationController;
use App\Modules\Event\Presentation\Http\Controllers\VenueEventInterestController;
use App\Modules\Event\Presentation\Http\Controllers\EventGameController;
use App\Modules\Event\Presentation\Http\Controllers\GameController;
use App\Modules\Event\Presentation\Http\Controllers\NestedGameController;
use App\Modules\Favorites\Presentation\Http\Controllers\FavoritesController;
use App\Modules\Finance\Presentation\Http\Controllers\AccountWalletController;
use App\Modules\Finance\Presentation\Http\Controllers\SuperadminWalletBonusGrantController;
use App\Modules\Finance\Presentation\Http\Controllers\WalletTransferController;
use App\Modules\Finance\Presentation\Http\Controllers\WalletTransferRecipientSearchController;
use App\Modules\Finance\Presentation\Http\Controllers\WalletTransferRequestController;
use App\Modules\Identity\Presentation\Http\Controllers\AccountAvatarController;
use App\Modules\Identity\Presentation\Http\Controllers\AccountController;
use App\Modules\Identity\Presentation\Http\Controllers\AccountParticipationRolesController;
use App\Modules\Identity\Presentation\Http\Controllers\AccountProfileController;
use App\Modules\Identity\Presentation\Http\Controllers\ActivateAccountAvatarController;
use App\Modules\Identity\Presentation\Http\Controllers\AuthController;
use App\Modules\Identity\Presentation\Http\Controllers\DeleteAccountAvatarController;
use App\Modules\Identity\Presentation\Http\Controllers\DeleteOwnAccountController;
use App\Modules\Identity\Presentation\Http\Controllers\ParticipantCatalogController;
use App\Modules\Identity\Presentation\Http\Controllers\PersonalDataDistributionConsentController;
use App\Modules\Identity\Presentation\Http\Controllers\PlayerCharacterFaceReferencePreviewController;
use App\Modules\Identity\Presentation\Http\Controllers\PlayerGenerationLogoController;
use App\Modules\Identity\Presentation\Http\Controllers\ProfileChangeRequestController;
use App\Modules\Identity\Presentation\Http\Controllers\PublicUserProfileController;
use App\Modules\Identity\Presentation\Http\Controllers\SearchPrivacyUsersController;
use App\Modules\Identity\Presentation\Http\Controllers\UpdateAccountPasswordController;
use App\Modules\Identity\Presentation\Http\Controllers\UpdateAccountPrivacySettingsController;
use App\Modules\Identity\Presentation\Http\Controllers\UpdateAccountNotificationSettingsController;
use App\Modules\Identity\Presentation\Http\Controllers\UpdateAccountProfileController;
use App\Modules\Identity\Presentation\Http\Controllers\UpdatePlayerProfileController;
use App\Modules\Identity\Presentation\Http\Controllers\ConfirmPlayerProfileController;
use App\Modules\Identity\Presentation\Http\Controllers\UpdateWalletTransferRequestPrivacyController;
use App\Modules\League\Presentation\Http\Controllers\LeagueController;
use App\Modules\League\Presentation\Http\Controllers\LeagueManagementController;
use App\Modules\Location\Presentation\Http\Controllers\AddressReverseGeocodeController;
use App\Modules\Location\Presentation\Http\Controllers\AddressSuggestController;
use App\Modules\Media\Presentation\Http\Controllers\EntityBannerController;
use App\Modules\Media\Presentation\Http\Controllers\LeagueBannerManagementController;
use App\Modules\Media\Presentation\Http\SiteMediaController;
use App\Modules\Notification\Presentation\Http\Controllers\AccountConversationRailController;
use App\Modules\Notification\Presentation\Http\Controllers\AccountConversationsController;
use App\Modules\Notification\Presentation\Http\Controllers\DirectMessagesController;
use App\Modules\Notification\Presentation\Http\Controllers\NotificationPopoverController;
use App\Modules\Notification\Presentation\Http\Controllers\OperatorConversationsController;
use App\Modules\Notification\Presentation\Http\Controllers\ProfileRequestThreadController;
use App\Modules\Notification\Presentation\Http\Controllers\SupportTicketsController;
use App\Modules\PlayInterest\Presentation\Http\Controllers\PlayIntentController;
use App\Modules\PlayInterest\Presentation\Http\Controllers\VenueGroupOfferController;
use App\Modules\PlayInterest\Presentation\Http\Controllers\VenueInterestGroupController;
use App\Modules\PlayInterest\Presentation\Http\Controllers\VenueSubscriptionController;
use App\Modules\Portal\Presentation\Http\Controllers\OperatorActivityHeartbeatController;
use App\Modules\Portal\Presentation\Http\Controllers\SiteSummaryController;
use App\Modules\Pricing\Presentation\Http\Controllers\AdminPricingController;
use App\Modules\Rewards\Presentation\Http\Controllers\AdminRewardsController;
use App\Modules\Shop\Presentation\Http\Controllers\ShopController;
use App\Modules\SportsSection\Presentation\Http\Controllers\AccountSportsSectionController;
use App\Modules\SportsSection\Presentation\Http\Controllers\SportsSectionCandidateController;
use App\Modules\SportsSection\Presentation\Http\Controllers\SportsSectionController;
use App\Modules\SportsSection\Presentation\Http\Controllers\SportsSectionPeopleController;
use App\Modules\SportsSection\Presentation\Http\Controllers\SportsSectionResourceController;
use App\Modules\SportsSection\Presentation\Http\Controllers\TrainingSessionController;
use App\Modules\Team\Presentation\Http\Controllers\AccountTeamsController;
use App\Modules\Team\Presentation\Http\Controllers\TeamController;
use App\Modules\Team\Presentation\Http\Controllers\TeamHiringController;
use App\Modules\Team\Presentation\Http\Controllers\TeamInvitationController;
use App\Modules\Team\Presentation\Http\Controllers\TeamPermissionController;
use App\Modules\Team\Presentation\Http\Controllers\TeamRoleController;
use App\Modules\Team\Presentation\Http\Controllers\TeamRosterController;
use App\Modules\Team\Presentation\Http\Controllers\TeamVenueController;
use App\Modules\Telegram\Presentation\Http\Controllers\StartTelegramBotLoginController;
use App\Modules\Telegram\Presentation\Http\Controllers\TelegramBotLoginStatusController;
use App\Modules\Telegram\Presentation\Http\Controllers\TelegramMiniAppController;
use App\Modules\Telegram\Presentation\Http\Controllers\TelegramWebLoginController;
use App\Modules\Tournament\Presentation\Http\Controllers\TournamentAdmissionController;
use App\Modules\Tournament\Presentation\Http\Controllers\TournamentCandidateSearchController;
use App\Modules\Tournament\Presentation\Http\Controllers\TournamentController;
use App\Modules\Tournament\Presentation\Http\Controllers\TournamentFormationController;
use App\Modules\Tournament\Presentation\Http\Controllers\TournamentMatchController;
use App\Modules\Tournament\Presentation\Http\Controllers\TournamentMatchSchedulingController;
use App\Modules\Tournament\Presentation\Http\Controllers\TournamentOnSiteRegistrationController;
use App\Modules\Tournament\Presentation\Http\Controllers\TournamentScheduleController;
use App\Modules\Tournament\Presentation\Http\Controllers\TournamentStaffCandidateSearchController;
use App\Modules\Uniform\Presentation\Http\Controllers\UniformDesignController;
use App\Modules\Venue\Presentation\Http\Controllers\BackofficeVenuePhotoOriginalController;
use App\Modules\Venue\Presentation\Http\Controllers\VenueCommercialMembershipController;
use App\Modules\Venue\Presentation\Http\Controllers\VenueConditionsController;
use App\Modules\Venue\Presentation\Http\Controllers\VenueController;
use App\Modules\Venue\Presentation\Http\Controllers\VenueCatalogDistanceController;
use App\Modules\Venue\Presentation\Http\Controllers\VenueScheduleDayController;
use App\Modules\Venue\Presentation\Http\Controllers\VenueMetroStationController;
use App\Modules\Venue\Presentation\Http\Controllers\VenueOwnershipClaimController;
use App\Modules\Venue\Presentation\Http\Controllers\VenuePhotoController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\BookingContributionController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueBookingController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueBookingConversationController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueBookingEventController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueBookingExtensionController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueBookingPaymentController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueExternalHoldController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueRentalInvoiceController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueRentalInvoiceTemplateController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueBookingPolicyController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueBookingProjectionController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenuePricingRuleController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueSpecialTermsController;
use App\Modules\VenueBooking\Presentation\Http\Controllers\VenueRentalQuoteController;
use App\Presentation\Theming\DesignThemePreviewController;
use App\Presentation\Theming\DesignThemeScriptController;
use App\Presentation\Theming\DesignThemeStylesheetController;
use App\Presentation\Theming\DesignThemeUiKitController;
use App\Modules\Identity\Application\Services\HomepagePreference;
use App\Modules\Identity\Presentation\Http\Controllers\UpdateHomepagePreferenceController;
use App\Presentation\Theming\ThemeResolver;
use App\Presentation\Theming\UpdateDesignThemePreferenceController;
use Filament\Http\Middleware\SetUpPanel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

$themeResolver = app(ThemeResolver::class);

Route::get('/', function (Request $request) use ($themeResolver) {
    if ($request->user()) {
        $destination = app(HomepagePreference::class)->destination($request->user());
        if ($destination !== null) {
            // Not a 301: the user's choice can change at any time.
            return redirect($destination, 302)
                ->header('Cache-Control', 'private, no-store')
                ->header('Vary', 'Cookie');
        }
    }

    // '/' is now personalized; prevent a proxy from caching the guest
    // homepage and serving it instead of the redirect to a signed-in user.
    $response = app(PageBuilderController::class)->home(app(PageBuilderRenderer::class))
        ?? $themeResolver->page('welcome');

    return $response->header('Cache-Control', 'private, no-store')
        ->header('Vary', 'Cookie');
})->name('welcome');

// Explicit way to see the original themed/CMS homepage even if '/' redirects.
// Never allow the Page Builder to replace this application-controlled URL.
Route::get('/home', function () use ($themeResolver) {
    $response = app(PageBuilderController::class)->home(app(PageBuilderRenderer::class))
        ?? $themeResolver->page('welcome');

    return $response
        ->header('X-Robots-Tag', 'noindex, follow')
        ->header('Link', '<'.route('welcome').'>; rel="canonical"')
        ->header('Cache-Control', 'private, no-store');
})->name('homepage.original');

// Federated public discovery; every entity query applies its public visibility rules.
Route::get('/search', \App\Modules\Content\Presentation\Http\Controllers\SiteSearchController::class)
    ->middleware('throttle:60,1')->name('site.search');

// Catalog-only storefront. Product route precedes category route.
Route::get('/shop', [ShopController::class, 'index'])->name('shop.index');
Route::get('/shop/p/{product:slug}', [ShopController::class, 'product'])->name('shop.product');
Route::get('/shop/create', [ShopController::class, 'create'])->name('shop.create');
Route::get('/shop/{category:slug}', [ShopController::class, 'category'])->name('shop.category');

Route::get('/backoffice/venues/{venue}/photos/{photo}/original', BackofficeVenuePhotoOriginalController::class)
    ->middleware(['auth', 'throttle:60,1'])
    ->whereNumber('venue')
    ->whereNumber('photo')
    ->name('backoffice.venue-photos.original');

Route::get('/backoffice/page-builder/preview/{page}', [PageBuilderController::class, 'preview'])
    ->middleware(['auth', 'throttle:30,1'])
    ->name('page-builder.preview')
    ->whereNumber('page');

// Isolated JS preview is authenticated and sandboxed by response CSP.
// The published route accepts only the current enabled content hash.
Route::get('/backoffice/page-builder/js-preview/{type}/{id}', [PageBuilderScriptController::class, 'preview'])
    ->middleware(['auth', 'throttle:30,1'])
    ->name('page-builder.js-preview')
    ->where(['type' => 'page|template|component', 'id' => '[0-9]+']);
Route::get('/page-builder/scripts/{type}/{id}/{hash}.js', [PageBuilderScriptController::class, 'show'])
    ->middleware('throttle:120,1')
    ->name('page-builder.script')
    ->where(['type' => 'page|template|component', 'id' => '[0-9]+', 'hash' => '[a-f0-9]{64}']);

Route::get('/page-builder/data/{source}', [PageBuilderController::class, 'data'])
    ->middleware('throttle:60,1')->name('page-builder.data')
    ->where('source', '[a-z_]+');

// Uniform workshop is a Git-owned reusable editor; Page Builder only supplies a trigger.
Route::get('/uniforms/workshop', [UniformDesignController::class, 'workshop'])->name('uniforms.workshop');
Route::get('/uniforms/options', [UniformDesignController::class, 'options'])->middleware('throttle:60,1')->name('uniforms.options');
Route::middleware('auth')->group(function (): void {
    Route::get('/account/uniforms', [UniformDesignController::class, 'my'])->name('account.uniforms');
    Route::get('/uniforms/projects', [UniformDesignController::class, 'index'])->name('uniforms.projects.index');
    Route::post('/uniforms/projects', [UniformDesignController::class, 'store'])
        ->middleware('throttle:12,1')->name('uniforms.projects.store');
    Route::get('/uniforms/teams/{team}', [UniformDesignController::class, 'teamShow'])
        ->middleware('throttle:60,1')->name('uniforms.teams.show');
    Route::post('/uniforms/teams/{team}', [UniformDesignController::class, 'teamSave'])
        ->middleware('throttle:24,1')->name('uniforms.teams.save');
    Route::get('/uniforms/teams/{team}/logo', [UniformDesignController::class, 'teamLogo'])
        ->name('uniforms.teams.logo');
    Route::get('/uniforms/projects/{design}', [UniformDesignController::class, 'show'])->name('uniforms.projects.show');
    Route::put('/uniforms/projects/{design}', [UniformDesignController::class, 'update'])
        ->middleware('throttle:24,1')->name('uniforms.projects.update');
    Route::delete('/uniforms/projects/{design}', [UniformDesignController::class, 'destroy'])
        ->middleware('throttle:12,1')->name('uniforms.projects.destroy');
    Route::get('/uniforms/projects/{design}/logo', [UniformDesignController::class, 'logo'])
        ->name('uniforms.projects.logo');
});

Route::get('/sitemap.xml', SeoSitemapController::class)->name('seo.sitemap');

Route::get('/assets/design-themes/{theme}/{revision}.css', DesignThemeStylesheetController::class)
    ->where('theme', '[a-z][a-z0-9_]{2,59}')->where('revision', '[a-f0-9]{16}')
    ->name('design-themes.css');
Route::get('/assets/design-themes/{theme}/{hash}.js', DesignThemeScriptController::class)
    ->middleware('throttle:120,1')
    ->where('theme', '[a-z][a-z0-9_]{2,59}')->where('hash', '[a-f0-9]{64}')
    ->name('design-themes.script');
Route::get('/backoffice/design-themes/preview/{theme}', DesignThemePreviewController::class)
    ->middleware('auth')->name('design-themes.preview');
Route::get('/backoffice/design-themes/ui-kit/{theme}', DesignThemeUiKitController::class)
    ->middleware(['auth', 'throttle:60,1'])->name('design-themes.ui-kit');

Route::post('/site-summary/heartbeat', SiteSummaryController::class)
    ->middleware('throttle:30,1')
    ->name('site-summary.heartbeat');

Route::post('/events/{event}/contextual-action', [\App\Modules\Identity\Presentation\Http\Controllers\ContextualActionController::class, 'stageEvent'])
    ->middleware('throttle:10,1')->block(10, 10)->name('contextual.event.stage');
Route::prefix('contextual-action/{intent}')->whereUuid('intent')->group(function (): void {
    $controller = \App\Modules\Identity\Presentation\Http\Controllers\ContextualActionController::class;
    Route::get('/', [$controller, 'show'])->middleware('throttle:60,1')->name('contextual.show');
    Route::post('/contact', [$controller, 'start'])->middleware('throttle:5,1')->block(10, 10)->name('contextual.contact.start');
    Route::post('/verify', [$controller, 'verify'])->middleware('throttle:10,1')->block(10, 10)->name('contextual.contact.verify');
    Route::post('/complete', [$controller, 'complete'])->middleware(['auth', 'throttle:10,1'])->block(10, 10)->name('contextual.complete');
    Route::post('/cancel', [$controller, 'cancel'])->middleware('throttle:10,1')->block(10, 10)->name('contextual.cancel');
});
Route::get('/contextual-password/{user}/{contact}', [\App\Modules\Identity\Presentation\Http\Controllers\ContextualPasswordController::class, 'show'])
    ->whereNumber('user')->whereNumber('contact')->middleware(['signed', 'throttle:10,1'])->name('contextual.password.show');
Route::post('/contextual-password/{user}/{contact}', [\App\Modules\Identity\Presentation\Http\Controllers\ContextualPasswordController::class, 'store'])
    ->whereNumber('user')->whereNumber('contact')->middleware(['signed', 'throttle:5,1'])->name('contextual.password.store');

Route::get('/login', function () use ($themeResolver) {
    return $themeResolver->page('auth.login');
})->name('login');

Route::get('/register', function () use ($themeResolver) {
    return $themeResolver->page('auth.register');
})->name('register');

Route::get('/r/{username}', ReferralEntryController::class)
    ->middleware('throttle:60,1')
    ->name('referral.entry');

Route::get('/privacy', function () use ($themeResolver) {
    return $themeResolver->page('legal.privacy');
})->name('privacy.policy')->defaults('breadcrumb', 'Персональные данные');

Route::middleware(['auth', 'throttle:30,1'])->prefix('account/privacy')->group(function (): void {
    Route::get('/distribution', [PersonalDataDistributionConsentController::class, 'show'])
        ->name('account.privacy.distribution');
    Route::put('/distribution', [PersonalDataDistributionConsentController::class, 'store'])
        ->name('account.privacy.distribution.update');
});

Route::prefix('news')->group(function () {
    Route::get('/', [NewsController::class, 'index'])
        ->name('news.index')
        ->defaults('breadcrumb', 'Новости');
    Route::get('/{contentItem:alias}', [NewsController::class, 'show'])
        ->name('news.show');
});

Route::get('/participants', ParticipantCatalogController::class)
    ->name('participants.index')
    ->defaults('breadcrumb', 'Участники');
Route::get('/players', ParticipantCatalogController::class)
    ->defaults('participant_role', 'player')
    ->name('participants.players')
    ->defaults('breadcrumb', 'Игроки');
Route::get('/coaches', ParticipantCatalogController::class)
    ->defaults('participant_role', 'coach')
    ->name('participants.coaches')
    ->defaults('breadcrumb', 'Тренеры');

Route::prefix('sections')->group(function () {
    Route::get('/', [SportsSectionController::class, 'index'])->name('sports-sections.index')->defaults('breadcrumb', 'Секции');
    Route::get('/{sportsSection}', [SportsSectionController::class, 'show'])->name('sports-sections.show');
});

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('guest', 'throttle:5,1')
        ->name('auth.login');

    Route::post('/register', [AuthController::class, 'register'])
        ->middleware('guest', 'throttle:5,1')
        ->name('auth.register');

    Route::post('/telegram', TelegramWebLoginController::class)
        ->middleware('guest', 'throttle:10,1')
        ->name('auth.telegram');

    Route::post('/telegram/bot/start', StartTelegramBotLoginController::class)
        ->middleware('guest', 'throttle:10,1')
        ->name('auth.telegram.bot.start');

    Route::post('/telegram/bot/status', TelegramBotLoginStatusController::class)
        ->middleware('guest', 'throttle:60,1')
        ->name('auth.telegram.bot.status');

    Route::post('/restore', [AuthController::class, 'restore'])
        ->middleware('throttle:5,1')
        ->name('auth.restore');

    Route::post('/logout', [AuthController::class, 'logout'])
        ->middleware('auth')
        ->name('auth.logout');

    Route::get('/logout', [AuthController::class, 'logout'])
        ->middleware('auth')
        ->name('logout');

    Route::post('/confirm', [AuthController::class, 'confirm'])
        ->middleware('auth', 'throttle:5,1')
        ->name('auth.confirm');

    /* trashed routes starts here DONT TOUCH SO FAR */
    Route::post('/resolve-login', [AuthController::class, 'resolveLogin'])
        ->middleware('throttle:10,1')
        ->name('auth.resolve-login');

    Route::post('/verify', [AuthController::class, 'verify'])
        ->middleware('throttle:10,1')
        ->name('auth.verify');
    /* trashed routes ends here */

});

Route::prefix('backoffice/content')
    ->middleware('auth', 'can:manage-content', SetUpPanel::class.':backoffice')
    ->group(function () {
        Route::get('/', [AdminContentController::class, 'index'])
            ->name('admin.content')
            ->defaults('breadcrumb', 'Контент');
        Route::get('/create', [AdminContentController::class, 'create'])
            ->name('admin.content.create')
            ->defaults('breadcrumb', 'Новый материал');
        Route::get('/catalog-landings/{landingId}/preview', [VenueController::class, 'index'])
            ->whereNumber('landingId')
            ->name('admin.content.catalog-landings.preview');
        Route::get('/seo', [AdminPageSeoController::class, 'index'])
            ->name('admin.content.seo')
            ->defaults('breadcrumb', 'SEO страниц');
        Route::get('/seo/{entityType}/{entityId}', [AdminPageSeoController::class, 'edit'])
            ->whereNumber('entityId')
            ->name('admin.content.seo.edit')
            ->defaults('breadcrumb', 'SEO страницы');
        Route::put('/seo/{entityType}/{entityId}', [AdminPageSeoController::class, 'update'])
            ->whereNumber('entityId')
            ->name('admin.content.seo.update');
        Route::post('/', [AdminContentController::class, 'store'])
            ->name('admin.content.store');
        Route::get('/{contentItem:alias}', [AdminContentController::class, 'edit'])
            ->name('admin.content.edit');
        Route::post('/{contentItem:alias}/project-update/verify-production', [AdminContentController::class, 'verifyProjectUpdateProduction'])
            ->name('admin.content.project-update.verify-production');
        Route::put('/{contentItem:alias}', [AdminContentController::class, 'update'])
            ->name('admin.content.update');
        Route::patch('/{contentItem:alias}/comments/{comment}', [\App\Modules\Content\Presentation\Http\Controllers\ContentCommentController::class, 'moderate'])
            ->whereNumber('comment')->name('admin.content.comments.moderate');
        Route::post('/{contentItem:alias}/images', [AdminContentController::class, 'storeInlineImage'])
            ->name('admin.content.images.store');
        Route::delete('/{contentItem:alias}/images/{media}', [AdminContentController::class, 'destroyInlineImage'])
            ->whereNumber('media')
            ->name('admin.content.images.destroy');
    });

Route::match(['GET', 'POST', 'PUT', 'DELETE'], '/admin/content/{path?}', function (Request $request) {
    $path = substr($request->getPathInfo(), strlen('/admin/content'));
    $query = $request->getQueryString();

    return redirect('/backoffice/content'.$path.($query === null ? '' : '?'.$query), 307);
})->where('path', '.*')->middleware('auth', 'can:manage-content');

Route::prefix('admin')
    ->middleware('auth', 'can:access-admin-panel')
    ->group(function () {
        Route::get('/', [AdminController::class, 'index'])->name('admin.dashboard')->defaults('breadcrumb', 'Панель управления');
        Route::prefix('acquisition')->group(function () {
            Route::get('/', [AdminAcquisitionController::class, 'index'])
                ->name('admin.acquisition.index')
                ->defaults('breadcrumb', 'Привлечение');
            Route::get('/create', [AdminAcquisitionController::class, 'create'])
                ->name('admin.acquisition.create')
                ->defaults('breadcrumb', 'Новая кампания');
            Route::get('/venues', [AdminAcquisitionController::class, 'venueCandidates'])
                ->middleware('throttle:60,1')
                ->name('admin.acquisition.venues');
            Route::get('/landing-candidates', [AdminAcquisitionController::class, 'landingCandidates'])
                ->middleware('throttle:60,1')
                ->name('admin.acquisition.landing-candidates');
            Route::post('/', [AdminAcquisitionController::class, 'store'])
                ->name('admin.acquisition.store');
            Route::get('/{campaign}/edit', [AdminAcquisitionController::class, 'edit'])
                ->whereNumber('campaign')
                ->name('admin.acquisition.edit')
                ->defaults('breadcrumb', 'Кампания');
            Route::put('/{campaign}', [AdminAcquisitionController::class, 'update'])
                ->whereNumber('campaign')
                ->name('admin.acquisition.update');
            Route::put('/{campaign}/flyer-content', [AdminAcquisitionController::class, 'updateFlyerContent'])
                ->whereNumber('campaign')
                ->name('admin.acquisition.flyer.content.update');
            Route::get('/{campaign}/qr.svg', [AdminAcquisitionController::class, 'qrSvg'])
                ->whereNumber('campaign')
                ->name('admin.acquisition.qr.svg');
            Route::get('/{campaign}/qr.png', [AdminAcquisitionController::class, 'qrPng'])
                ->whereNumber('campaign')
                ->name('admin.acquisition.qr.png');
            Route::get('/{campaign}/flyer', [AdminAcquisitionController::class, 'flyerPreview'])
                ->whereNumber('campaign')
                ->name('admin.acquisition.flyer.preview');
            Route::get('/{campaign}/flyer.pdf', [AdminAcquisitionController::class, 'flyerPdf'])
                ->whereNumber('campaign')
                ->name('admin.acquisition.flyer.pdf');
        });
        Route::get('/profile-change-requests', [AdminProfileChangeRequestsController::class, 'index'])
            ->middleware('can:review-profile-changes')
            ->name('admin.profile-change-requests')->defaults('breadcrumb', 'Заявки на изменение профиля');
        Route::post('/profile-change-requests/{profileChangeRequest}/review', [AdminProfileChangeRequestsController::class, 'review'])
            ->middleware('can:review-profile-changes')
            ->name('admin.profile-change-requests.review');
        Route::get('/users', [AdminUsersController::class, 'index'])->name('admin.users')->defaults('breadcrumb', 'Пользователи');
        Route::get('/users/{user}/edit', [AdminUsersController::class, 'edit'])
            ->middleware('can:manage-users-as-superadmin')
            ->name('admin.users.edit')
            ->defaults('breadcrumb', 'Редактирование пользователя');
        Route::put('/users/{user}', [AdminUsersController::class, 'update'])
            ->middleware('can:manage-users-as-superadmin')
            ->name('admin.users.update');
        Route::post('/users/bulk-delete', [AdminUsersController::class, 'bulkDelete'])
            ->middleware('can:manage-users-as-superadmin')
            ->name('admin.users.bulk-delete');
        Route::post('/users/bulk-restore', [AdminUsersController::class, 'bulkRestore'])
            ->middleware('can:manage-users-as-superadmin')
            ->name('admin.users.bulk-restore');
        Route::post('/users/{user}/status', [AdminUsersController::class, 'updateStatus'])
            ->middleware('can:manage-users-as-superadmin')
            ->name('admin.users.status.update');
        Route::post('/users/{user}/system-role', [AdminUsersController::class, 'updateSystemRole'])
            ->middleware('can:manage-user-system-role,user')
            ->name('admin.users.system-role.update');
        Route::post('/users/{user}/operational-permissions', [AdminUsersController::class, 'updateOperationalPermissions'])
            ->middleware('can:manage-user-operational-permissions,user')
            ->name('admin.users.operational-permissions.update');
        Route::redirect('/venues/dublicates', '/admin/venues/duplicates')->name('admin.venues.dublicates');
        Route::get('/venues/duplicates', [AdminVenueDuplicatesController::class, 'index'])->name('admin.venues.duplicates')->defaults('breadcrumb', 'Дубли площадок');
        Route::post('/venues/duplicates/merge', [AdminVenueDuplicatesController::class, 'mergeBatch'])->name('admin.venues.duplicates.merge-batch');
        Route::post('/venues/duplicates/{venueDuplicate}/merge', [AdminVenueDuplicatesController::class, 'merge'])->name('admin.venues.duplicates.merge');
        Route::get('/venues', [AdminVenuesController::class, 'index'])->name('admin.venues')->defaults('breadcrumb', 'Площадки');
        Route::get('/venues/{venue}/edit', [AdminVenuesController::class, 'edit'])
            ->middleware('can:edit-venues-as-superadmin')
            ->name('admin.venues.edit')
            ->defaults('breadcrumb', 'Редактирование площадки');
        Route::put('/venues/{venue}', [AdminVenuesController::class, 'update'])
            ->middleware('can:edit-venues-as-superadmin')
            ->name('admin.venues.update');
        // Keep old bookmarks working, without retaining a separate editor or write endpoint.
        Route::get('/venues/{venue}/schedule', function (\App\Modules\Venue\Domain\Models\Venue $venue) {
            abort_unless(\App\Filament\Backoffice\Resources\Venues\VenueResource::canEdit($venue)
                && app(\App\Modules\Venue\Application\Services\BackofficeScheduleAccess::class)->allows(auth('web')->user(), $venue), 403);

            return redirect()->to(\App\Filament\Backoffice\Resources\Venues\VenueResource::getUrl('schedule-studio', ['record' => $venue->id], panel: 'backoffice'));
        })->middleware('can:edit-venues-as-superadmin')->name('admin.venues.schedule.edit');
        Route::post('/venues/{venue}/photos', [AdminVenuesController::class, 'storePhoto'])
            ->middleware('can:edit-venues-as-superadmin', 'throttle:10,1')->name('admin.venues.photos.store');
        Route::patch('/venues/{venue}/photos/{photo}/active', [AdminVenuesController::class, 'activatePhoto'])
            ->middleware('can:edit-venues-as-superadmin', 'throttle:20,1')->whereNumber('photo')->name('admin.venues.photos.activate');
        Route::delete('/venues/{venue}/photos/{photo}', [AdminVenuesController::class, 'destroyPhoto'])
            ->middleware('can:edit-venues-as-superadmin', 'throttle:20,1')->whereNumber('photo')->name('admin.venues.photos.destroy');
        Route::post('/venues/bulk-delete', [AdminVenuesController::class, 'bulkDelete'])->name('admin.venues.bulk-delete');
        Route::post('/venues/bulk-restore', [AdminVenuesController::class, 'bulkRestore'])->name('admin.venues.bulk-restore');
        Route::post('/venues/bulk-block', [AdminVenuesController::class, 'bulkBlock'])->name('admin.venues.bulk-block');
        Route::post('/venues/bulk-unblock', [AdminVenuesController::class, 'bulkUnblock'])->name('admin.venues.bulk-unblock');
        Route::post('/venues/{venue}/status', [AdminVenuesController::class, 'updateStatus'])->name('admin.venues.status.update');
        Route::delete('/venues/{venue}', [AdminVenuesController::class, 'destroy'])->name('admin.venues.destroy');
        Route::post('/venues/{venueId}/restore', [AdminVenuesController::class, 'restore'])->whereNumber('venueId')->name('admin.venues.restore');
        Route::post('/venues/moderation/{moderationRequest}/approve', [AdminVenuesController::class, 'approve'])->name('admin.venues.moderation.approve');
        Route::post('/venues/moderation/{moderationRequest}/reject', [AdminVenuesController::class, 'reject'])->name('admin.venues.moderation.reject');
        Route::prefix('venue-ownership-claims')
            ->middleware(['venue-rental-feature:rental_flow', 'can:manage-users-as-superadmin'])
            ->group(function () {
                Route::get('/', [AdminVenueOwnershipClaimsController::class, 'index'])->name('admin.venue-ownership-claims.index');
                Route::post('/{venueOwnershipClaim}/approve', [AdminVenueOwnershipClaimsController::class, 'approve'])->name('admin.venue-ownership-claims.approve');
                Route::post('/{venueOwnershipClaim}/reject', [AdminVenueOwnershipClaimsController::class, 'reject'])->name('admin.venue-ownership-claims.reject');
            });
        Route::get('/events', [AdminEventsController::class, 'index'])->name('admin.events')->defaults('breadcrumb', 'Мероприятия');
        Route::get('/teams', [AdminTeamsController::class, 'index'])->name('admin.teams')->defaults('breadcrumb', 'Команды');
        Route::prefix('pricing')->group(function () {
            Route::get('/', [AdminPricingController::class, 'index'])
                ->name('admin.pricing.index')
                ->defaults('breadcrumb', 'Прайс');
            Route::post('/categories', [AdminPricingController::class, 'storeCategory'])->name('admin.pricing.categories.store');
            Route::put('/categories/{category}', [AdminPricingController::class, 'updateCategory'])->name('admin.pricing.categories.update');
            Route::delete('/categories/{category}', [AdminPricingController::class, 'destroyCategory'])->name('admin.pricing.categories.destroy');
            Route::post('/services', [AdminPricingController::class, 'storeService'])->name('admin.pricing.services.store');
            Route::put('/services/{service}', [AdminPricingController::class, 'updateService'])->name('admin.pricing.services.update');
            Route::delete('/services/{service}', [AdminPricingController::class, 'destroyService'])->name('admin.pricing.services.destroy');
            Route::post('/variants', [AdminPricingController::class, 'storeVariant'])->name('admin.pricing.variants.store');
            Route::put('/variants/{variant}', [AdminPricingController::class, 'updateVariant'])->name('admin.pricing.variants.update');
            Route::delete('/variants/{variant}', [AdminPricingController::class, 'destroyVariant'])->name('admin.pricing.variants.destroy');
            Route::post('/prices', [AdminPricingController::class, 'storePrice'])->name('admin.pricing.prices.store');
            Route::patch('/prices/{price}/deactivate', [AdminPricingController::class, 'deactivatePrice'])->name('admin.pricing.prices.deactivate');
        });
        Route::prefix('rewards')
            ->middleware('can:manage-rewards-as-superadmin')
            ->group(function () {
                Route::get('/', [AdminRewardsController::class, 'index'])
                    ->name('admin.rewards.index')
                    ->defaults('breadcrumb', 'Вознаграждения');
                Route::post('/', [AdminRewardsController::class, 'store'])
                    ->name('admin.rewards.store');
                Route::put('/{reward}', [AdminRewardsController::class, 'update'])
                    ->whereNumber('reward')
                    ->name('admin.rewards.update');
                Route::delete('/{reward}', [AdminRewardsController::class, 'destroy'])
                    ->whereNumber('reward')
                    ->name('admin.rewards.destroy');
            });
        Route::get('/audit', [AdminAuditController::class, 'index'])->name('admin.audit')->defaults('breadcrumb', 'Аудит');
        Route::get('/account-dashboard', [AdminAccountDashboardController::class, 'index'])
            ->name('admin.account-dashboard.index');
        Route::post('/account-dashboard/widgets', [AdminAccountDashboardController::class, 'store'])
            ->middleware('throttle:20,1')->name('admin.account-dashboard.widgets.store');
        Route::put('/account-dashboard/widgets/{widget}', [AdminAccountDashboardController::class, 'update'])
            ->middleware('throttle:20,1')->name('admin.account-dashboard.widgets.update');
        Route::delete('/account-dashboard/widgets/{widget}', [AdminAccountDashboardController::class, 'destroy'])
            ->middleware('throttle:20,1')->name('admin.account-dashboard.widgets.destroy');
        Route::get('/settings', [AdminSettingsController::class, 'index'])->name('admin.settings');
        Route::get('/telegram-chats', [AdminTelegramChatsController::class, 'index'])
            ->name('admin.telegram-chats')
            ->defaults('breadcrumb', 'Telegram-чаты');
        Route::post('/telegram-chats', [AdminTelegramChatsController::class, 'store'])
            ->name('admin.telegram-chats.store');
        Route::put('/telegram-chats/{telegramChat}', [AdminTelegramChatsController::class, 'update'])
            ->name('admin.telegram-chats.update');
    });

Route::prefix('leagues')->group(function () {
    Route::get('/', [LeagueController::class, 'index'])->name('leagues.index')->defaults('breadcrumb', 'Лиги');
    Route::middleware('auth')->group(function () {
        Route::get('/create', [LeagueManagementController::class, 'createLeague'])->name('leagues.create');
        Route::post('/', [LeagueManagementController::class, 'storeLeague'])->middleware('throttle:10,1')->name('leagues.store');
        Route::get('/{league}/edit', [LeagueManagementController::class, 'editLeague'])
            ->whereNumber('league')->name('leagues.manage');
        Route::put('/{league}', [LeagueManagementController::class, 'updateLeague'])
            ->whereNumber('league')->name('leagues.update');
        Route::get('/{league}/seasons/create', [LeagueManagementController::class, 'createSeason'])
            ->whereNumber('league')->name('leagues.seasons.create');
        Route::post('/{league}/seasons', [LeagueManagementController::class, 'storeSeason'])
            ->whereNumber('league')->middleware('throttle:10,1')->name('leagues.seasons.store');
        Route::get('/{league}/seasons/{season}/edit', [LeagueManagementController::class, 'editSeason'])
            ->whereNumber('league')->whereNumber('season')->name('leagues.seasons.manage');
        Route::put('/{league}/seasons/{season}', [LeagueManagementController::class, 'updateSeason'])
            ->whereNumber('league')->whereNumber('season')->name('leagues.seasons.update');
    });
    Route::get('/{league}', [LeagueController::class, 'show'])->name('leagues.show');
    Route::get('/{league}/seasons/{season}', [LeagueController::class, 'season'])->whereNumber('season')->name('leagues.seasons.show');
});

Route::prefix('venues')->group(function () {
    Route::post('/distance-location', VenueCatalogDistanceController::class)
        ->middleware('throttle:30,1')
        ->name('venues.distance-location');
    Route::get('/', [VenueController::class, 'index'])
        ->name('venues')
        ->defaults('breadcrumb', 'Площадки');
    Route::get('/search', [VenueController::class, 'search'])
        ->middleware('throttle:60,1')
        ->name('venues.search');
    Route::get('/{alias}/nearby-map', [VenueController::class, 'nearbyMap'])
        ->middleware('throttle:30,1')->name('venues.nearby-map');
    Route::get('/proximity-check', [VenueController::class, 'proximityCheck'])
        ->middleware('throttle:30,1')
        ->name('venues.proximity-check');
    Route::middleware('auth')->group(function () {
        Route::get('/create', [VenueController::class, 'create'])
            ->withoutMiddleware('auth')->name('venues.create')
            ->defaults('breadcrumb', 'Добавить площадку');
        Route::post('/', [VenueController::class, 'store'])
            ->name('venues.store');
        Route::middleware('venue-rental-feature:rental_flow')->group(function () {
            Route::get('/{venue}/ownership-claim', [VenueOwnershipClaimController::class, 'create'])
                ->whereNumber('venue')
                ->name('venues.ownership-claims.create');
            Route::post('/{venue}/ownership-claims', [VenueOwnershipClaimController::class, 'store'])
                ->whereNumber('venue')
                ->name('venues.ownership-claims.store');
        });
    });
    Route::middleware('venue-rental-feature:rental_flow')->group(function () {
        Route::get('/{venue}/rental', [VenueRentalQuoteController::class, 'show'])
            ->whereNumber('venue')
            ->name('venues.rental.show');
        Route::post('/{venue}/rental/quote', [VenueRentalQuoteController::class, 'quote'])
            ->whereNumber('venue')
            ->name('venues.rental.quote');
        Route::get('/{venue}/rental/quote/status', [VenueRentalQuoteController::class, 'status'])
            ->whereNumber('venue')
            ->middleware('throttle:60,1')
            ->name('venues.rental.quote.status');
        Route::get('/{venue}/rental/availability', [VenueBookingProjectionController::class, 'availability'])
            ->middleware('venue-rental-feature:portal')
            ->whereNumber('venue')
            ->name('venues.rental.availability');
    });
    Route::get('/{venue}/schedule/refresh-status', \App\Modules\Venue\Presentation\Http\Controllers\VenueScheduleRefreshStatusController::class)
        ->whereNumber('venue')->middleware('throttle:30,1')->name('venues.schedule.refresh-status');
    Route::get('/{venue}/schedule/day', VenueScheduleDayController::class)
        ->whereNumber('venue')
        ->middleware('throttle:30,1')
        ->name('venues.schedule.day');
    Route::get('/{alias}/preview', [VenueController::class, 'preview'])
        ->middleware('throttle:60,1')
        ->name('venues.preview');
    Route::get('/{venue}/interest-group', VenueInterestGroupController::class)
        ->whereNumber('venue')->name('venues.interest-group');
    Route::get('/collections/{landingSlug}', [VenueController::class, 'index'])
        ->where('landingSlug', \App\Modules\Content\Application\Services\VenueCatalogLandingNavigation::SLUG_PATTERN)
        ->name('venues.collections.show')
        ->defaults('breadcrumb', 'Подборки площадок');
    Route::get('/{venue}/reviews', [\App\Modules\Venue\Presentation\Http\Controllers\VenueReviewController::class, 'index'])
        ->whereNumber('venue')->middleware('throttle:60,1')->name('venues.reviews.index');
    Route::post('/{venue}/reviews', [\App\Modules\Venue\Presentation\Http\Controllers\VenueReviewController::class, 'store'])
        ->whereNumber('venue')->middleware(['auth', 'throttle:20,1'])->name('venues.reviews.store');
    Route::patch('/{venue}/reviews/{review}', [\App\Modules\Venue\Presentation\Http\Controllers\VenueReviewController::class, 'update'])
        ->whereNumber('venue')->whereNumber('review')->middleware(['auth', 'throttle:20,1'])->name('venues.reviews.update');
    Route::get('/{alias}', [VenueController::class, 'show'])->name('venues.show');
});

Route::prefix('account/venue-ownership-claims')
    ->middleware(['venue-rental-feature:rental_flow', 'auth'])
    ->group(function () {
        Route::get('/{venueOwnershipClaim}', [VenueOwnershipClaimController::class, 'show'])
            ->name('account.venue-ownership-claims.show');
        Route::post('/{venueOwnershipClaim}/cancel', [VenueOwnershipClaimController::class, 'cancel'])
            ->name('account.venue-ownership-claims.cancel');
    });

Route::middleware(['venue-rental-feature:rental_flow', 'throttle:20,1'])->group(function (): void {
    Route::get('/venues/{venue}/pre-requests/prepare', [\App\Modules\VenueBooking\Presentation\Http\Controllers\VenueRentalQuoteController::class, 'prepareRequest'])
        ->whereNumber('venue')->name('venues.pre-requests.prepare');
    Route::post('/venues/{venue}/pre-requests/stage', [\App\Modules\VenueBooking\Presentation\Http\Controllers\VenueRentalQuoteController::class, 'stageInquiry'])
        ->whereNumber('venue')->name('venues.pre-requests.stage');
    Route::get('/venues/{venue}/pre-requests/register/{token}', [\App\Modules\VenueBooking\Presentation\Http\Controllers\RentalInquiryRegistrationController::class, 'show'])
        ->whereNumber('venue')->whereUuid('token')->name('venues.pre-requests.registration');
    Route::post('/venues/{venue}/pre-requests/register/{token}', [\App\Modules\VenueBooking\Presentation\Http\Controllers\RentalInquiryRegistrationController::class, 'register'])
        ->whereNumber('venue')->whereUuid('token')->middleware('throttle:5,1')->name('venues.pre-requests.registration.store');
});

Route::middleware(['venue-rental-feature:rental_flow', 'auth'])->group(function (): void {
    $controller = \App\Modules\VenueBooking\Presentation\Http\Controllers\VenueRentalPreRequestController::class;
    Route::get('/venues/{venue}/pre-requests/resume/{token}', [$controller, 'resumeInquiry'])
        ->whereNumber('venue')->whereUuid('token')->name('venues.pre-requests.resume');
    Route::post('/venues/{venue}/pre-requests/resume/{token}', [$controller, 'completeInquiry'])
        ->whereNumber('venue')->whereUuid('token')->middleware('throttle:20,1')->name('venues.pre-requests.complete');
    Route::post('/venues/{venue}/pre-requests/resume/{token}/code', [\App\Modules\VenueBooking\Presentation\Http\Controllers\RentalInquiryRegistrationController::class, 'sendCode'])
        ->whereNumber('venue')->whereUuid('token')->middleware('throttle:5,1')->name('venues.pre-requests.registration.code');
    Route::post('/venues/{venue}/pre-requests/resume/{token}/verify', [\App\Modules\VenueBooking\Presentation\Http\Controllers\RentalInquiryRegistrationController::class, 'confirmCode'])
        ->whereNumber('venue')->whereUuid('token')->middleware('throttle:10,1')->name('venues.pre-requests.registration.verify');
    Route::post('/venues/{venue}/pre-requests', [$controller, 'store'])->middleware('throttle:20,1')->name('venues.pre-requests.store');
    Route::get('/account/venues/{venue}/schedule-studio/requests', \App\Modules\VenueBooking\Presentation\Http\Controllers\ScheduleStudioRequestsController::class)
        ->whereNumber('venue')->middleware('throttle:30,1')->name('account.venues.schedule-studio.requests');
    Route::get('/account/venues/{venue}/schedule-studio/external-rentals', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ScheduleStudioExternalRentalsController::class, 'index'])
        ->whereNumber('venue')->middleware('throttle:30,1')->name('account.venues.schedule-studio.external-rentals');
    Route::post('/account/venues/{venue}/schedule-studio/external-rentals', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ScheduleStudioExternalRentalsController::class, 'store'])
        ->whereNumber('venue')->middleware('throttle:20,1')->name('account.venues.schedule-studio.external-rentals.store');
    Route::get('/account/venues/{venue}/schedule-studio/external-rentals/{record}/link', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ScheduleStudioExternalRentalsController::class, 'linkCandidates'])
        ->whereNumber('venue')->whereUuid('record')->middleware('throttle:30,1')->name('account.venues.schedule-studio.external-rentals.link');
    Route::post('/account/venues/{venue}/schedule-studio/external-rentals/{record}/link', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ScheduleStudioExternalRentalsController::class, 'proposeLink'])
        ->whereNumber('venue')->whereUuid('record')->middleware('throttle:10,1')->name('account.venues.schedule-studio.external-rentals.propose-link');
    Route::get('/account/venue-pre-requests', [$controller, 'index'])->name('account.venue-pre-requests.index');
    Route::get('/account/venue-pre-requests/{preRequest}', [$controller, 'show'])->name('account.venue-pre-requests.show');
    Route::post('/account/venue-pre-requests/{preRequest}/offer', [$controller, 'offer'])->middleware('throttle:20,1')->name('account.venue-pre-requests.offer');
    Route::post('/account/venue-pre-requests/{preRequest}/respond', [$controller, 'respond'])->name('account.venue-pre-requests.respond');
    Route::post('/account/venue-pre-requests/{preRequest}/withdraw', [$controller, 'withdraw'])->name('account.venue-pre-requests.withdraw');
    Route::middleware('venue-rental-feature:conversations')->group(function () use ($controller): void {
        Route::post('/account/venue-pre-requests/{preRequest}/messages', [$controller, 'send'])->middleware('throttle:20,1')->name('account.venue-pre-requests.send');
        Route::post('/account/venue-pre-requests/{preRequest}/information', [$controller, 'information'])->middleware('throttle:20,1')->name('account.venue-pre-requests.information');
        Route::get('/account/venue-pre-requests/{preRequest}/information/{message}/{choice}', [$controller, 'reviewInformation'])->middleware('throttle:30,1')->name('account.venue-pre-requests.information.review');
        Route::get('/account/venue-pre-requests/{preRequest}/files/{message}', [$controller, 'download'])->name('account.venue-pre-requests.download');
    });
});

Route::prefix('account/venues/{venue}/invoice-templates')
    ->middleware(['venue-rental-feature:invoices', 'auth'])
    ->group(function (): void {
        Route::get('/', [VenueRentalInvoiceTemplateController::class, 'index'])->name('account.venues.invoice-templates.index');
        Route::post('/', [VenueRentalInvoiceTemplateController::class, 'store'])->name('account.venues.invoice-templates.store');
        Route::put('/{template}', [VenueRentalInvoiceTemplateController::class, 'update'])->name('account.venues.invoice-templates.update');
        Route::delete('/{template}', [VenueRentalInvoiceTemplateController::class, 'destroy'])->name('account.venues.invoice-templates.destroy');
    });

Route::prefix('account/venue-bookings')
    ->middleware(['venue-rental-feature:rental_flow', 'auth'])
    ->group(function () {
        Route::post('/', [VenueBookingController::class, 'store'])->name('account.venue-bookings.store');
        Route::middleware('venue-rental-feature:portal')->group(function (): void {
            Route::get('/', [VenueBookingProjectionController::class, 'requester'])
                ->name('account.venue-bookings.index')
                ->defaults('breadcrumb', 'Заявки на аренду');
            Route::get('/inbox', [VenueBookingProjectionController::class, 'owner'])
                ->name('account.venue-bookings.inbox')
                ->defaults('breadcrumb', 'Входящие заявки');
            Route::get('/{venueBooking}/timeline', [VenueBookingProjectionController::class, 'timeline'])
                ->name('account.venue-bookings.timeline')
                ->defaults('breadcrumb', 'История заявки');
        });
        Route::get('/{venueBooking}/cancellation-assessment', [VenueBookingController::class, 'cancellationAssessment'])
            ->middleware('throttle:30,1')
            ->name('account.venue-bookings.cancellation-assessment');
        Route::get('/{venueBooking}/status', [VenueBookingController::class, 'status'])
            ->middleware('throttle:5,1')
            ->name('account.venue-bookings.status');
        Route::get('/{venueBooking}', [VenueBookingController::class, 'show'])
            ->name('account.venue-bookings.show')
            ->defaults('breadcrumb', 'Заявка на аренду');
        Route::post('/{venueBooking}/accept', [VenueBookingController::class, 'accept'])->name('account.venue-bookings.accept');
        Route::middleware('venue-rental-feature:external_holds')->group(function (): void {
            Route::post('/{venueBooking}/external-hold/confirm', [VenueExternalHoldController::class, 'confirm'])
                ->name('account.venue-bookings.external-hold.confirm');
        });
        Route::middleware('venue-rental-feature:invoices')->group(function (): void {
            Route::post('/{venueBooking}/invoices', [VenueRentalInvoiceController::class, 'issue'])->name('account.venue-bookings.invoices.issue');
            Route::post('/{venueBooking}/invoices/{invoice}/claim', [VenueRentalInvoiceController::class, 'claim'])->name('account.venue-bookings.invoices.claim');
            Route::post('/{venueBooking}/invoices/{invoice}/settle', [VenueRentalInvoiceController::class, 'settle'])->name('account.venue-bookings.invoices.settle');
        });
        Route::post('/{venueBooking}/reject', [VenueBookingController::class, 'reject'])->name('account.venue-bookings.reject');
        Route::post('/{venueBooking}/cancel', [VenueBookingController::class, 'cancel'])->name('account.venue-bookings.cancel');
        Route::post('/{venueBooking}/confirm', [VenueBookingController::class, 'confirm'])->name('account.venue-bookings.confirm');
        Route::post('/{venueBooking}/extensions', [VenueBookingExtensionController::class, 'store'])->name('account.venue-bookings.extensions.store');
        Route::post('/{venueBooking}/extensions/{extensionRequest}/approve', [VenueBookingExtensionController::class, 'approve'])->name('account.venue-bookings.extensions.approve');
        Route::post('/{venueBooking}/extensions/{extensionRequest}/reject', [VenueBookingExtensionController::class, 'reject'])->name('account.venue-bookings.extensions.reject');
        Route::post('/{venueBooking}/extensions/{extensionRequest}/cancel', [VenueBookingExtensionController::class, 'cancel'])->name('account.venue-bookings.extensions.cancel');
        Route::middleware('venue-rental-feature:external_payment')->group(function (): void {
            Route::post('/{venueBooking}/payment-window', [VenueBookingPaymentController::class, 'open'])->name('account.venue-bookings.payment.open');
            Route::post('/{venueBooking}/payments/{paymentAttempt}/claim', [VenueBookingPaymentController::class, 'claim'])->name('account.venue-bookings.payment.claim');
            Route::post('/{venueBooking}/payments/{paymentAttempt}/confirm', [VenueBookingPaymentController::class, 'confirm'])->name('account.venue-bookings.payment.confirm');
            Route::post('/{venueBooking}/payments/{paymentAttempt}/reject', [VenueBookingPaymentController::class, 'reject'])->name('account.venue-bookings.payment.reject');
        });
        Route::post('/{venueBooking}/attendance-rounds', [VenueBookingAttendanceController::class, 'store'])
            ->middleware('venue-rental-feature:attendance_v2')
            ->name('venue-booking-attendance.store');
        Route::middleware('venue-rental-feature:conversations')->group(function (): void {
            Route::get('/{venueBooking}/conversation', [VenueBookingConversationController::class, 'index'])->name('account.venue-bookings.conversation.index');
            Route::post('/{venueBooking}/conversation/messages', [VenueBookingConversationController::class, 'store'])->middleware('throttle:20,1')->name('account.venue-bookings.conversation.store');
            Route::post('/{venueBooking}/conversation/attachments', [VenueBookingConversationController::class, 'attach'])->middleware('throttle:10,1')->name('account.venue-bookings.conversation.attach');
            Route::get('/{venueBooking}/conversation/messages/{message}/attachment', [VenueBookingConversationController::class, 'download'])->middleware('throttle:60,1')->name('account.venue-bookings.conversation.attachment');
            Route::post('/{venueBooking}/conversation/{conversation}/read', [VenueBookingConversationController::class, 'read'])->middleware('throttle:60,1')->name('account.venue-bookings.conversation.read');
        });
        Route::get('/{venueBooking}/event/create-draft', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ExistingEventBookingLinkController::class, 'createDraft'])
            ->middleware('venue-rental-feature:booking_events')->name('account.venue-bookings.event.draft.create');
        Route::post('/{venueBooking}/event/create-draft', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ExistingEventBookingLinkController::class, 'storeDraft'])
            ->middleware(['venue-rental-feature:booking_events', 'throttle:10,1'])->name('account.venue-bookings.event.draft.store');
        Route::get('/{venueBooking}/event/link', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ExistingEventBookingLinkController::class, 'fromBooking'])
            ->middleware('venue-rental-feature:booking_events')->name('account.venue-bookings.event.link');
        Route::post('/{venueBooking}/event/link', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ExistingEventBookingLinkController::class, 'attachFromBooking'])
            ->middleware(['venue-rental-feature:booking_events', 'throttle:10,1'])->name('account.venue-bookings.event.attach');
        Route::get('/{venueBooking}/event/create', [VenueBookingEventController::class, 'create'])
            ->middleware('venue-rental-feature:booking_events')
            ->name('account.venue-bookings.event.create');
        Route::post('/{venueBooking}/event', [VenueBookingEventController::class, 'store'])
            ->middleware('venue-rental-feature:booking_events')
            ->name('account.venue-bookings.event.store');
        Route::post('/{venueBooking}/event/{event}/reschedule', [VenueBookingEventController::class, 'reschedule'])
            ->middleware('venue-rental-feature:booking_events')
            ->name('account.venue-bookings.event.reschedule');
        Route::middleware('venue-rental-feature:contributions')->group(function (): void {
            Route::get('/{venueBooking}/contributions', [BookingContributionController::class, 'show'])->name('account.venue-bookings.contributions.show');
            Route::post('/{venueBooking}/contributions', [BookingContributionController::class, 'store'])->name('account.venue-bookings.contributions.store');
            Route::delete('/{venueBooking}/contributions/me', [BookingContributionController::class, 'destroy'])->name('account.venue-bookings.contributions.destroy');
        });
    });

Route::middleware(['auth', 'venue-rental-feature:rental_flow', 'venue-rental-feature:conversations'])
    ->controller(\App\Modules\VenueBooking\Presentation\Http\Controllers\ExternalRentalClaimController::class)
    ->group(function (): void {
        Route::post('/venues/{venue}/external-rental-claims', 'store')->whereNumber('venue')->middleware('throttle:10,1')->name('venues.external-rental-claims.store');
        Route::post('/account/external-rental-claims/{claim}/link', 'saveLink')->whereUuid('claim')->middleware(['venue-rental-feature:booking_events', 'throttle:10,1'])->name('account.external-rental-claims.link.save');
        Route::get('/account/external-rental-claims/{claim}/link', 'link')->whereUuid('claim')->middleware(['venue-rental-feature:booking_events', 'throttle:30,1'])->name('account.external-rental-claims.link');
        Route::get('/account/external-rental-claims/moderation', 'moderation')->middleware('throttle:30,1')->name('account.external-rental-claims.moderation');
        Route::post('/account/external-rental-claims/{claim}/handover', 'handover')->whereUuid('claim')->middleware('throttle:10,1')->name('account.external-rental-claims.handover');
        Route::get('/account/external-rental-claims/{claim}', 'show')->whereUuid('claim')->middleware('throttle:60,1')->name('account.external-rental-claims.show');
        Route::post('/account/external-rental-claims/{claim}/review', 'review')->whereUuid('claim')->middleware('throttle:20,1')->name('account.external-rental-claims.review');
        Route::post('/account/external-rental-claims/{claim}/files', 'upload')->whereUuid('claim')->middleware('throttle:10,1')->name('account.external-rental-claims.upload');
        Route::get('/account/external-rental-claims/{claim}/files/{file}', 'download')->whereUuid('claim')->whereUuid('file')->middleware('throttle:30,1')->name('account.external-rental-claims.files');
    });

Route::prefix('account/rental-conversations')
    ->middleware(['auth', 'venue-rental-feature:rental_flow', 'venue-rental-feature:conversations'])
    ->controller(\App\Modules\VenueBooking\Presentation\Http\Controllers\RentalConversationEdgeController::class)
    ->group(function (): void {
        Route::get('/{edge}', 'show')->whereUuid('edge')->middleware('throttle:60,1')->name('account.rental-conversations.show');
        Route::get('/{edge}/messages', 'index')->whereUuid('edge')->middleware('throttle:60,1')->name('account.rental-conversations.index');
        Route::post('/{edge}/messages', 'store')->whereUuid('edge')->middleware('throttle:20,1')->name('account.rental-conversations.store');
        Route::post('/{edge}/read', 'read')->whereUuid('edge')->middleware('throttle:60,1')->name('account.rental-conversations.read');
    });

Route::prefix('account/venue-booking-attendance')
    ->middleware(['venue-rental-feature:attendance_v2', 'auth'])
    ->group(function () {
        Route::get('/{venueBookingAttendanceRound}', [VenueBookingAttendanceController::class, 'show'])
            ->name('venue-booking-attendance.show')
            ->defaults('breadcrumb', 'Подтверждение явки');
        Route::post('/{venueBookingAttendanceRound}/response', [VenueBookingAttendanceController::class, 'respond'])
            ->name('venue-booking-attendance.respond');
        Route::post('/{venueBookingAttendanceRound}/close', [VenueBookingAttendanceController::class, 'close'])
            ->name('venue-booking-attendance.close');
    });

Route::prefix('rental-interest')
    ->middleware('venue-rental-feature:coordination')
    ->group(function () {
        Route::get('/{venueRentalCoordination}', [VenueRentalCoordinationController::class, 'show'])
            ->name('venue-rental-coordinations.show')
            ->defaults('breadcrumb', 'Сбор на аренду');
        Route::middleware('auth')->group(function () {
            Route::post('/', [VenueRentalCoordinationController::class, 'store'])
                ->name('venue-rental-coordinations.store');
            Route::post('/{venueRentalCoordination}/join', [VenueRentalCoordinationController::class, 'join'])
                ->name('venue-rental-coordinations.join');
            Route::post('/{venueRentalCoordination}/leave', [VenueRentalCoordinationController::class, 'leave'])
                ->name('venue-rental-coordinations.leave');
            Route::post('/{venueRentalCoordination}/close', [VenueRentalCoordinationController::class, 'close'])
                ->name('venue-rental-coordinations.close');
            Route::post('/{venueRentalCoordination}/booking', [VenueRentalCoordinationController::class, 'convert'])
                ->middleware('venue-rental-feature:rental_flow')
                ->name('venue-rental-coordinations.convert');
        });
    });

Route::get('/users/{user:username}/preview', [PublicUserProfileController::class, 'preview'])->name('users.preview');
Route::get('/users/id/{user}/preview', [PublicUserProfileController::class, 'preview'])->whereNumber('user')->defaults('by_id', true)->name('users.id.preview');
Route::get('/users/id/{user}', [PublicUserProfileController::class, 'show'])->whereNumber('user')->defaults('by_id', true)->name('users.id.show');
Route::get('/users/id/{user}/{role}', [PublicUserProfileController::class, 'show'])->whereNumber('user')->where('role', 'player|coach|referee|statistician|media|venue_related|organizer')->defaults('by_id', true)->name('users.id.role');
Route::get('/users/{user:username}', [PublicUserProfileController::class, 'show'])->name('users.show');
Route::get('/users/{user:username}/{role}', [PublicUserProfileController::class, 'show'])
    ->where('role', 'player|coach|referee|statistician|media|venue_related|organizer')->name('users.role');

Route::get('/events', [EventController::class, 'index'])->name('events.index')->defaults('breadcrumb', 'Мероприятия');
Route::post('/events', [EventController::class, 'store'])->middleware('auth')->name('events.store');

Route::prefix('events')->middleware(\App\Modules\Event\Presentation\Http\Middleware\ProtectPreparationDraft::class)->group(function () {
    Route::get('/quick-create/teams', \App\Modules\Event\Presentation\Http\Controllers\EventGamePlanningTeamSearchController::class)
        ->middleware('throttle:60,1')->name('events.funnel.teams');
    Route::get('/{event}/games/{game}', [EventGameController::class, 'show'])
        ->whereNumber('game')
        ->name('events.games.show')
        ->defaults('breadcrumb', 'Игра');

    Route::middleware('auth')->group(function () {
        Route::get('/create', [EventController::class, 'create'])
            ->withoutMiddleware('auth')->name('events.create')
            ->defaults('breadcrumb', 'Новое мероприятие');
        Route::post('/quick-create', [\App\Modules\Event\Presentation\Http\Controllers\EventFirstCreationController::class, 'store'])
            ->middleware('throttle:10,1')->name('events.funnel.store');
        Route::get('/drafts', [\App\Modules\Event\Presentation\Http\Controllers\EventDraftController::class, 'index'])->name('events.drafts.index');
        Route::post('/drafts', [\App\Modules\Event\Presentation\Http\Controllers\EventFirstCreationController::class, 'store'])
            ->middleware('throttle:10,1')->name('events.drafts.store');
        Route::patch('/{event}/draft/{section}', [\App\Modules\Event\Presentation\Http\Controllers\EventDraftController::class, 'save'])
            ->where('section', 'base|schedule|participants|pricing|rental|settings')->name('events.drafts.save');
        Route::post('/{event}/draft/check', [\App\Modules\Event\Presentation\Http\Controllers\EventDraftController::class, 'check'])
            ->middleware('throttle:60,1')->name('events.drafts.check');
        Route::post('/{event}/draft/publish', [\App\Modules\Event\Presentation\Http\Controllers\EventDraftController::class, 'publish'])
            ->middleware('throttle:10,1')->name('events.drafts.publish');
        Route::post('/{event}/schedule-preferences', [\App\Modules\Event\Presentation\Http\Controllers\EventFirstCreationController::class, 'schedule'])
            ->middleware('throttle:10,1')->name('events.funnel.schedule');
        Route::get('/{event}/edit', [EventController::class, 'edit'])
            ->name('events.edit')
            ->defaults('breadcrumb', 'Редактирование мероприятия');
        Route::put('/{event}', [EventController::class, 'update'])->name('events.update');
        Route::get('/{event}/interests/{interest}', [EventVenueInterestConversationController::class, 'show'])
            ->whereNumber('interest')->name('events.interests.show');
        Route::get('/{event}/interests/{interest}/messages', [EventVenueInterestConversationController::class, 'messages'])
            ->whereNumber('interest')->name('events.interests.messages');
        Route::post('/{event}/interests/{interest}/messages', [EventVenueInterestConversationController::class, 'send'])
            ->whereNumber('interest')->middleware('throttle:20,1')->name('events.interests.messages.store');
        Route::post('/{event}/interests/{interest}/proposals', [EventVenueInterestConversationController::class, 'propose'])
            ->whereNumber('interest')->middleware('throttle:10,1')->name('events.interests.proposals.store');
        Route::post('/{event}/interests/{interest}/proposals/{proposal}/decline', [EventVenueInterestConversationController::class, 'decline'])
            ->whereNumber('interest')->whereNumber('proposal')->name('events.interests.proposals.decline');
        Route::get('/{event}/booking/link', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ExistingEventBookingLinkController::class, 'fromEvent'])
            ->middleware(['venue-rental-feature:rental_flow', 'venue-rental-feature:booking_events'])->name('events.booking.link');
        Route::post('/{event}/booking/link', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ExistingEventBookingLinkController::class, 'attachFromEvent'])
            ->middleware(['venue-rental-feature:rental_flow', 'venue-rental-feature:booking_events', 'throttle:10,1'])->name('events.booking.attach');
        Route::post('/{event}/booking/request-external-link', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ExistingEventBookingLinkController::class, 'requestExternal'])
            ->middleware(['venue-rental-feature:rental_flow', 'venue-rental-feature:booking_events', 'throttle:10,1'])->name('events.booking.request-external-link');
        Route::post('/{event}/booking/external-claim', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ExternalRentalClaimController::class, 'storeForEvent'])
            ->middleware(['venue-rental-feature:rental_flow', 'venue-rental-feature:booking_events', 'venue-rental-feature:conversations', 'throttle:10,1'])->name('events.booking.external-claim');
        Route::post('/{event}/booking/detach', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ExistingEventBookingLinkController::class, 'detachRental'])
            ->middleware(['venue-rental-feature:rental_flow', 'venue-rental-feature:booking_events', 'throttle:10,1'])->name('events.booking.detach');
        Route::post('/{event}/booking/detach-external', [\App\Modules\VenueBooking\Presentation\Http\Controllers\ExistingEventBookingLinkController::class, 'detachExternal'])
            ->middleware(['venue-rental-feature:rental_flow', 'venue-rental-feature:booking_events', 'throttle:10,1'])->name('events.booking.detach-external');
        Route::post('/{event}/booking/quote', [EventVenueBookingController::class, 'quote'])
            ->middleware('throttle:20,1')->name('events.booking.quote');
        Route::post('/{event}/booking', [EventVenueBookingController::class, 'store'])
            ->middleware('throttle:10,1')->name('events.booking.store');
        Route::post('/{event}/participants', [EventController::class, 'join'])
            ->name('events.join');
        Route::delete('/{event}/participants/me', [EventController::class, 'leave'])
            ->name('events.leave');
        Route::patch('/{event}/participants/me', [EventController::class, 'participation'])
            ->name('events.participation');
        Route::get('/{event}/share/candidates', [\App\Modules\Event\Presentation\Http\Controllers\EventReportController::class,'candidates'])->middleware('throttle:30,1')->name('events.share.candidates');
        Route::patch('/{event}/closure', [EventController::class, 'setClosure'])->middleware('throttle:10,1')->name('events.closure');
        Route::patch('/{event}/feedback-settings', [\App\Modules\Event\Presentation\Http\Controllers\EventReportController::class, 'settings'])->name('events.feedback.settings');
        Route::post('/{event}/report', [\App\Modules\Event\Presentation\Http\Controllers\EventReportController::class, 'store'])->name('events.report.store');
        Route::delete('/{event}/report/media/{media}', [\App\Modules\Event\Presentation\Http\Controllers\EventReportController::class, 'destroy'])->whereNumber('media')->name('events.report.media.destroy');
        Route::put('/{event}/report/reaction', [\App\Modules\Social\Presentation\Http\Controllers\EventSocialWallController::class, 'reaction'])
            ->name('events.report.reaction');
        Route::post('/{event}/wall', [\App\Modules\Social\Presentation\Http\Controllers\EventSocialWallController::class, 'store'])
            ->name('events.wall.store');
        Route::patch('/{event}/wall/{entry}', [\App\Modules\Social\Presentation\Http\Controllers\EventSocialWallController::class, 'update'])
            ->whereNumber('entry')->name('events.wall.update');
        Route::delete('/{event}/wall/{entry}', [\App\Modules\Social\Presentation\Http\Controllers\EventSocialWallController::class, 'destroy'])
            ->whereNumber('entry')->name('events.wall.delete');
        Route::get('/{event}/participation-invoices', [\App\Modules\Event\Presentation\Http\Controllers\EventParticipationInvoiceController::class, 'index'])
            ->middleware('throttle:60,1')->name('events.participation-invoices.index')->defaults('breadcrumb', 'Счета за участие');
        Route::post('/{event}/participation-invoices', [\App\Modules\Event\Presentation\Http\Controllers\EventParticipationInvoiceController::class, 'store'])
            ->middleware('throttle:10,1')->name('events.participation-invoices.store');
        Route::post('/{event}/participation-invoices/preview', [\App\Modules\Event\Presentation\Http\Controllers\EventParticipationInvoiceController::class, 'preview'])
            ->middleware('throttle:10,1')->name('events.participation-invoices.preview');
        Route::post('/{event}/participation-invoices/apply', [\App\Modules\Event\Presentation\Http\Controllers\EventParticipationInvoiceController::class, 'apply'])
            ->middleware('throttle:10,1')->name('events.participation-invoices.apply');
        Route::post('/{event}/participation-invoices/adjustments/{adjustment}/settle', [\App\Modules\Event\Presentation\Http\Controllers\EventParticipationInvoiceController::class, 'settleAdjustment'])
            ->whereUuid('adjustment')->middleware('throttle:10,1')->name('events.participation-invoices.adjustments.settle');
        Route::post('/{event}/participation-invoices/{invoice}/settle', [\App\Modules\Event\Presentation\Http\Controllers\EventParticipationInvoiceController::class, 'settle'])
            ->whereUuid('invoice')->middleware('throttle:10,1')->name('events.participation-invoices.settle');
        Route::get('/{event}/participation-invitations', [\App\Modules\Invitation\Presentation\Http\Controllers\EventParticipationManagementController::class, 'index'])
            ->middleware('throttle:60,1')->name('events.participation-invitations.index')->defaults('breadcrumb', 'Персональные приглашения');
        Route::post('/{event}/participation-invitations', [\App\Modules\Invitation\Presentation\Http\Controllers\EventParticipationManagementController::class, 'store'])
            ->middleware('throttle:10,1')->name('events.participation-invitations.store');
        Route::get('/{event}/participation-invitations/links/{link}/history', [\App\Modules\Invitation\Presentation\Http\Controllers\EventParticipationManagementController::class, 'history'])
            ->whereNumber('link')->middleware('throttle:120,1')->name('events.participation-invitations.links.history');
        Route::post('/{event}/participation-invitations/links/{kind}/{link}/revoke', [\App\Modules\Invitation\Presentation\Http\Controllers\EventParticipationManagementController::class, 'revokeLink'])
            ->where('kind', 'shared|individual')->whereNumber('link')->middleware('throttle:10,1')->name('events.participation-invitations.links.revoke');
        Route::get('/{event}/attendance-invitations', [\App\Modules\Invitation\Presentation\Http\Controllers\EventAttendanceManagementController::class, 'index'])
            ->middleware('throttle:60,1')->name('events.attendance-invitations.index')->defaults('breadcrumb', 'Фактические участники');
        Route::post('/{event}/attendance-invitations', [\App\Modules\Invitation\Presentation\Http\Controllers\EventAttendanceManagementController::class, 'store'])
            ->middleware('throttle:20,1')->name('events.attendance-invitations.store');
        Route::post('/{event}/attendance-invitations/{invitation}/rotate', [\App\Modules\Invitation\Presentation\Http\Controllers\EventAttendanceManagementController::class, 'rotate'])
            ->whereNumber('invitation')->middleware('throttle:20,1')->name('events.attendance-invitations.rotate');
        Route::post('/{event}/attendance-invitations/{invitation}/revoke', [\App\Modules\Invitation\Presentation\Http\Controllers\EventAttendanceManagementController::class, 'revoke'])
            ->whereNumber('invitation')->middleware('throttle:20,1')->name('events.attendance-invitations.revoke');
        Route::get('/{event}/participants/candidates', [EventController::class, 'participantCandidates'])
            ->middleware('throttle:60,1')
            ->name('events.participants.candidates');
        Route::post('/{event}/participants/manage', [EventController::class, 'addParticipant'])
            ->name('events.participants.manage.store');
        Route::patch('/{event}/participants/{participant}/manage/status', [EventController::class, 'updateManagedParticipantStatus'])
            ->whereNumber('participant')
            ->name('events.participants.manage.status');
        Route::post('/{event}/participants/{participant}/responsibility', [EventController::class, 'requestResponsibility'])
            ->whereNumber('participant')
            ->name('events.participants.responsibility.request');
        Route::patch('/{event}/participants/{participant}/responsibility', [EventController::class, 'respondResponsibility'])
            ->whereNumber('participant')
            ->name('events.participants.responsibility.respond');
        Route::put('/{event}/participants/{participant}/responsibility/permissions', [EventController::class, 'updateResponsibilityPermissions'])
            ->whereNumber('participant')
            ->name('events.participants.responsibility.permissions.update');
        Route::delete('/{event}/participants/{participant}/responsibility', [EventController::class, 'removeResponsibility'])
            ->whereNumber('participant')
            ->name('events.participants.responsibility.destroy');
        Route::post('/{event}/cancel', [EventController::class, 'cancel'])->name('events.cancel');
        Route::put('/{event}/result', [EventController::class, 'complete'])->name('events.result.update');
        Route::post('/{event}/result/photos', [EventController::class, 'storeResultPhoto'])
            ->middleware('throttle:10,1')->name('events.result.photos.store');
        Route::put('/{event}/result/photos/{photo}', [EventController::class, 'updateResultPhoto'])
            ->middleware('throttle:30,1')->whereNumber('photo')->name('events.result.photos.update');
        Route::delete('/{event}/result/photos/{photo}', [EventController::class, 'destroyResultPhoto'])
            ->middleware('throttle:20,1')->whereNumber('photo')->name('events.result.photos.destroy');
        Route::post('/{event}/planned-games', [\App\Modules\Event\Presentation\Http\Controllers\EventGamePlanningController::class, 'store'])->name('events.planned-games.store');
        Route::put('/{event}/planned-games/{game}', [\App\Modules\Event\Presentation\Http\Controllers\EventGamePlanningController::class, 'update'])->whereNumber('game')->name('events.planned-games.update');
        Route::delete('/{event}/planned-games/{game}', [\App\Modules\Event\Presentation\Http\Controllers\EventGamePlanningController::class, 'destroy'])->whereNumber('game')->name('events.planned-games.destroy');
        Route::post('/{event}/games', [GameController::class, 'createMiniGame'])->name('events.games.store');
        Route::get('/{event}/games/{game}/manage', [NestedGameController::class, 'manage'])->whereNumber('game')->name('events.games.manage');
        Route::put('/{event}/games/{game}', [NestedGameController::class, 'update'])->whereNumber('game')->name('events.games.update');
        Route::delete('/{event}/games/{game}', [NestedGameController::class, 'destroy'])->whereNumber('game')->name('events.games.destroy');
        Route::patch('/{event}/games/{game}/cancel', [NestedGameController::class, 'cancel'])->whereNumber('game')->name('events.games.cancel');
        Route::patch('/{event}/games/{game}/roster', [NestedGameController::class, 'roster'])->whereNumber('game')->name('events.games.roster');
        Route::patch('/{event}/games/{game}/score', [NestedGameController::class, 'score'])->whereNumber('game')->name('events.games.score');
        Route::get('/{event}/games/{game}/historical-corrections', [\App\Modules\Event\Presentation\Http\Controllers\GameHistoricalCorrectionController::class, 'index'])
            ->whereNumber('game')->middleware('throttle:60,1')->name('events.games.historical-corrections.index');
        Route::post('/{event}/games/{game}/historical-corrections', [\App\Modules\Event\Presentation\Http\Controllers\GameHistoricalCorrectionController::class, 'store'])
            ->whereNumber('game')->middleware('throttle:20,1')->name('events.games.historical-corrections.store');
        Route::post('/{event}/games/{game}/historical-corrections/{correction}/decision', [\App\Modules\Event\Presentation\Http\Controllers\GameHistoricalCorrectionController::class, 'decide'])
            ->whereNumber('game')->whereNumber('correction')->middleware('throttle:20,1')->name('events.games.historical-corrections.decide');
        Route::patch('/{event}/games/{game}/statistics', [NestedGameController::class, 'statistics'])->whereNumber('game')->name('events.games.statistics');
        Route::patch('/{event}/games/{game}/statistics/complete', [NestedGameController::class, 'completeStatistics'])->whereNumber('game')->name('events.games.statistics.complete');
        Route::post('/{event}/games/{game}/statistics/confirm', [NestedGameController::class, 'confirmStatistics'])->whereNumber('game')->name('events.games.statistics.confirm');
        Route::get('/{event}/games/{game}/lifecycle', [NestedGameController::class, 'lifecycle'])->whereNumber('game')->name('events.games.lifecycle.show');
        Route::post('/{event}/games/{game}/start', [NestedGameController::class, 'start'])->whereNumber('game')->name('events.games.start');
        Route::post('/{event}/games/{game}/end', [NestedGameController::class, 'end'])->whereNumber('game')->name('events.games.end');
        Route::post('/{event}/games/{game}/end-early', [NestedGameController::class, 'endEarly'])->whereNumber('game')->name('events.games.end-early');
        Route::post('/{event}/games/{game}/periods/end', [NestedGameController::class, 'endPeriod'])->whereNumber('game')->name('events.games.periods.end');
        Route::post('/{event}/games/{game}/periods/start-next', [NestedGameController::class, 'startNextPeriod'])->whereNumber('game')->name('events.games.periods.start-next');
        Route::put('/{event}/games/{game}/lineup', [NestedGameController::class, 'lineup'])->whereNumber('game')->name('events.games.lineup.update');
    });

    Route::get('/{event}/report/media/{media}', [\App\Modules\Event\Presentation\Http\Controllers\EventReportController::class, 'media'])->whereNumber('media')->name('events.report.media');
    Route::get('/{event}/wall', [\App\Modules\Social\Presentation\Http\Controllers\EventSocialWallController::class, 'index'])
        ->name('events.wall.index')->middleware('throttle:90,1');
    Route::get('/{event}', [EventController::class, 'show'])
        ->name('events.show');
});

Route::prefix('tournaments')->group(function () {
    Route::get('/', [TournamentController::class, 'index'])->name('tournaments.index')->defaults('breadcrumb', 'Турниры');
    Route::get('/{tournament}/check-in', [TournamentOnSiteRegistrationController::class, 'show'])->name('tournaments.on-site.show');
    Route::get('/{tournament}/check-in/username', [TournamentOnSiteRegistrationController::class, 'username'])->middleware('throttle:30,1')->name('tournaments.on-site.username');
    Route::post('/{tournament}/check-in', [TournamentOnSiteRegistrationController::class, 'store'])->middleware('throttle:10,1')->name('tournaments.on-site.store');
    Route::middleware('auth')->group(function () {
        Route::get('/create', [TournamentController::class, 'create'])->withoutMiddleware('auth')->name('tournaments.create')->defaults('breadcrumb', 'Новый турнир');
        Route::post('/', [TournamentController::class, 'store'])->name('tournaments.store');
        Route::get('/{tournament}/manage', [TournamentController::class, 'manage'])->name('tournaments.manage');
        Route::put('/{tournament}', [TournamentController::class, 'update'])->name('tournaments.update');
        Route::patch('/{tournament}/status', [TournamentController::class, 'status'])->name('tournaments.status');
        Route::post('/{tournament}/staff', [TournamentController::class, 'inviteStaff'])->name('tournaments.staff.invite');
        Route::get('/{tournament}/staff/candidates', TournamentStaffCandidateSearchController::class)->name('tournaments.staff.candidates');
        Route::post('/{tournament}/admissions/invite', [TournamentAdmissionController::class, 'invite'])->name('tournaments.admissions.invite');
        Route::get('/{tournament}/admissions/candidates', TournamentCandidateSearchController::class)->name('tournaments.admissions.candidates');
        Route::post('/{tournament}/admissions/apply', [TournamentAdmissionController::class, 'apply'])->name('tournaments.admissions.apply');
        Route::post('/{tournament}/admissions/{admission}/respond', [TournamentAdmissionController::class, 'respond'])->whereNumber('admission')->name('tournaments.admissions.respond');
        Route::delete('/{tournament}/admissions/{admission}', [TournamentAdmissionController::class, 'revoke'])->whereNumber('admission')->name('tournaments.admissions.revoke');
        Route::post('/{tournament}/admissions/{admission}/block-on-site', [TournamentAdmissionController::class, 'blockOnSite'])->whereNumber('admission')->name('tournaments.admissions.block-on-site');
        Route::patch('/{tournament}/on-site-registration', [TournamentAdmissionController::class, 'toggleOnSite'])->name('tournaments.on-site.toggle');
        Route::post('/{tournament}/formation/preview', [TournamentFormationController::class, 'preview'])->name('tournaments.formation.preview');
        Route::post('/{tournament}/formation/apply', [TournamentFormationController::class, 'apply'])->name('tournaments.formation.apply');
        Route::delete('/{tournament}/formation', [TournamentFormationController::class, 'disband'])->name('tournaments.formation.disband');
        Route::post('/{tournament}/participant-pool/lock', [TournamentAdmissionController::class, 'lockPool'])->name('tournaments.participant-pool.lock');
        Route::delete('/{tournament}/participant-pool/lock', [TournamentAdmissionController::class, 'unlockPool'])->name('tournaments.participant-pool.unlock');
        Route::post('/{tournament}/schedule/preview', [TournamentScheduleController::class, 'preview'])->name('tournaments.schedule.preview');
        Route::post('/{tournament}/schedule/apply', [TournamentScheduleController::class, 'apply'])->name('tournaments.schedule.apply');
        Route::post('/{tournament}/matches', [TournamentMatchController::class, 'store'])->name('tournaments.matches.store');
        Route::patch('/{tournament}/matches/reorder', [TournamentMatchController::class, 'reorder'])->name('tournaments.matches.reorder');
        Route::delete('/{tournament}/matches/{match}', [TournamentMatchController::class, 'destroy'])->whereNumber('match')->name('tournaments.matches.destroy');
        Route::post('/{tournament}/matches/{match}/schedule', TournamentMatchSchedulingController::class)->whereNumber('match')->name('tournaments.matches.schedule');
        Route::put('/{tournament}/matches/{match}/schedule', [TournamentMatchSchedulingController::class, 'update'])->whereNumber('match')->name('tournaments.matches.reschedule');
        Route::patch('/{tournament}/staff/{membership}', [TournamentController::class, 'updateStaff'])->whereNumber('membership')->name('tournaments.staff.update');
        Route::post('/{tournament}/staff/{membership}/respond', [TournamentController::class, 'respondStaff'])->whereNumber('membership')->name('tournaments.staff.respond');
        Route::delete('/{tournament}/staff/{membership}', [TournamentController::class, 'revokeStaff'])->whereNumber('membership')->name('tournaments.staff.revoke');
        Route::delete('/{tournament}', [TournamentController::class, 'destroy'])->name('tournaments.destroy');
    });
    Route::get('/{tournament}', [TournamentController::class, 'show'])->name('tournaments.show');
});

Route::prefix('teams')->group(function () {
    Route::get('/', [TeamController::class, 'index'])->name('teams.index')->defaults('breadcrumb', 'Команды');
    Route::middleware('auth')->group(function () {
        Route::get('/create', [TeamController::class, 'create'])->withoutMiddleware('auth')->name('teams.create')->defaults('breadcrumb', 'Новая команда');
        Route::get('/name-suggestion', [TeamController::class, 'suggestName'])->middleware(['can:team-create', 'throttle:60,1'])->name('teams.name-suggestion');
        Route::post('/', [TeamController::class, 'store'])->middleware('can:team-create')->name('teams.store');
        Route::get('/{team}/edit', [TeamController::class, 'edit'])->name('teams.edit')->defaults('breadcrumb', 'Управление командой');
        Route::put('/{team}', [TeamController::class, 'update'])->name('teams.update');
        Route::get('/{team}/venues', [TeamVenueController::class, 'index'])->name('teams.venues.index')->defaults('breadcrumb', 'Площадки');
        Route::post('/{team}/venues', [TeamVenueController::class, 'store'])->name('teams.venues.store');
        Route::delete('/{team}/venues/{relation}', [TeamVenueController::class, 'destroy'])->whereNumber('relation')->name('teams.venues.destroy');
        Route::get('/{team}/hiring', [TeamHiringController::class, 'index'])->name('teams.hiring.index')->defaults('breadcrumb', 'Набор в команду');
        Route::post('/{team}/hiring', [TeamHiringController::class, 'store'])->name('teams.hiring.store');
        Route::put('/{team}/hiring/{hiringPosition}', [TeamHiringController::class, 'update'])->whereNumber('hiringPosition')->name('teams.hiring.update');
        Route::patch('/{team}/hiring/{hiringPosition}/status', [TeamHiringController::class, 'status'])->whereNumber('hiringPosition')->name('teams.hiring.status');
        Route::delete('/{team}', [TeamController::class, 'destroy'])->name('teams.destroy');
        Route::post('/{team}/logo', [TeamController::class, 'storeLogo'])
            ->middleware('throttle:10,1')->name('teams.logo.store');
        Route::delete('/{team}/logo', [TeamController::class, 'destroyLogo'])
            ->middleware('throttle:20,1')->name('teams.logo.destroy');
        Route::delete('/{team}/members/{membership}', [TeamController::class, 'removeMember'])
            ->whereNumber('membership')->name('teams.members.destroy');
        Route::put('/{team}/roster', [TeamRosterController::class, 'update'])->name('teams.roster.update');
        Route::get('/{team}/invitation-candidates', [TeamInvitationController::class, 'search'])->name('teams.invitations.search');
        Route::post('/{team}/invitations', [TeamInvitationController::class, 'store'])->name('teams.invitations.store');
        Route::patch('/{team}/members/{membership}/captain', [TeamRoleController::class, 'captain'])->whereNumber('membership')->name('teams.members.captain');
        Route::put('/{team}/members/{membership}/permissions', [TeamPermissionController::class, 'update'])->whereNumber('membership')->name('teams.members.permissions');
        Route::patch('/team-invitations/{membership}', [TeamInvitationController::class, 'respond'])->whereNumber('membership')->name('teams.invitations.respond');
    });
    Route::get('/{team}', [TeamController::class, 'show'])->name('teams.show');
});

Route::prefix('coordination')->group(function () {
    Route::get('/', [CoordinationController::class, 'index'])
        ->name('coordination.index')
        ->defaults('breadcrumb', 'Опросы');

    Route::middleware('auth')->group(function () {
        Route::get('/create', [CoordinationController::class, 'create'])
            ->withoutMiddleware('auth')->name('coordination.create')
            ->defaults('breadcrumb', 'Новый опрос');
        Route::post('/', [CoordinationController::class, 'store'])
            ->middleware('can:coordination-create')
            ->name('coordination.store');
        Route::post('/{coordination}/vote', [CoordinationController::class, 'vote'])
            ->name('coordination.vote');
        Route::post('/{coordination}/suggestion', [CoordinationController::class, 'suggest'])
            ->name('coordination.suggestion');
        Route::post('/{coordination}/close', [CoordinationController::class, 'close'])
            ->name('coordination.close');
        Route::post('/{coordination}/decision', [CoordinationController::class, 'decide'])
            ->name('coordination.decision');
        Route::post('/{coordination}/cancel', [CoordinationController::class, 'cancel'])
            ->name('coordination.cancel');
        Route::post('/{coordination}/event', [CoordinationController::class, 'createEvent'])
            ->name('coordination.event.store');
        Route::post('/{coordination}/event-change', [CoordinationController::class, 'applyEventChange'])
            ->name('coordination.event-change.apply');
    });

    Route::get('/{coordination}', [CoordinationController::class, 'show'])
        ->name('coordination.show')
        ->defaults('breadcrumb', 'Опрос');
});

Route::get('/integrations/address-suggest', AddressSuggestController::class)
    ->middleware(['throttle:30,1'])
    ->name('integrations.address-suggest');

Route::post('/integrations/address-reverse', AddressReverseGeocodeController::class)
    ->middleware(['throttle:20,1'])
    ->name('integrations.address-reverse');

Route::get('/integrations/main', [TelegramMiniAppController::class, 'main'])
    ->name('integrations.main');

Route::get('/telegram', [TelegramMiniAppController::class, 'home'])
    ->name('integrations.telegram.main');

Route::post('/integrations/telegram/auth', [TelegramMiniAppController::class, 'authenticate'])
    ->middleware(['throttle:20,1'])
    ->name('integrations.telegram.auth');

// Group routes for authenticated users
Route::middleware('auth')->group(function () use ($themeResolver) {

    // Dashboard route
    Route::get('/dashboard', fn () => $themeResolver->page('dashboard'))->name('dashboard');

    // Account routes
    Route::prefix('account')->group(function () {
        Route::get('/', [AccountController::class, 'index'])
            ->name('account')
            ->defaults('breadcrumb', 'Аккаунт');
        Route::post('/presence/heartbeat',
            OperatorActivityHeartbeatController::class)
            ->middleware('throttle:20,1')->name('account.presence.heartbeat');

        Route::get('/dashboard/widgets', AccountDashboardRefreshController::class)
            ->middleware('throttle:30,1')->name('account.dashboard.widgets');
        Route::get('/dashboard/widgets/{widget}/data', AccountDashboardWidgetDataController::class)
            ->whereNumber('widget')->middleware('throttle:60,1')->name('account.dashboard.widgets.data');
        Route::patch('/dashboard/widgets/order', [AccountDashboardPreferencesController::class, 'reorder'])
            ->middleware('throttle:20,1')->name('account.dashboard.widgets.order');
        Route::get('/settings/dashboard', [AccountDashboardPreferencesController::class, 'index'])
            ->name('account.settings.dashboard')->defaults('breadcrumb', 'Дашборд');
        Route::post('/settings/dashboard', [AccountDashboardPreferencesController::class, 'update'])
            ->middleware('throttle:12,1')->name('account.settings.dashboard.update');
        Route::get('/profile/overview', function (ThemeResolver $themes) {
            if ($themes->active() !== 'mskba_app') {
                return redirect()->route('account');
            }

            return ThemeResolver::page('account.section-overview', ['sectionKey' => 'profile', 'heading' => 'Профиль']);
        })->name('account.profile.overview')->defaults('breadcrumb', 'Профиль');
        Route::get('/participation', function (ThemeResolver $themes) {
            if ($themes->active() !== 'mskba_app') {
                return redirect()->route('account');
            }

            return ThemeResolver::page('account.section-overview', ['sectionKey' => 'participation', 'heading' => 'Участие']);
        })->name('account.participation')->defaults('breadcrumb', 'Участие');
        Route::get('/roles/overview', fn () => redirect()->route('account.roles'))
            ->name('account.roles.overview')->defaults('breadcrumb', 'Роли в проекте');
        Route::get('/profile', AccountProfileController::class)
            ->name('account.profile')->defaults('breadcrumb', 'Профиль');
        Route::patch('/profile', UpdateAccountProfileController::class)
            ->middleware('throttle:20,1')
            ->name('account.profile.update');
        Route::get('/my-events', \App\Modules\Event\Presentation\Http\Controllers\AccountMyEventsController::class)
            ->name('account.my-events')->defaults('breadcrumb', 'Мои мероприятия');
        Route::get('/my-games', fn (\Illuminate\Http\Request $request) => redirect()->route('account.my-events', [...$request->query(), 'type' => 'game']))
            ->name('account.my-games')->defaults('breadcrumb', 'Мои мероприятия');
        Route::get('/my-trainings', fn (\Illuminate\Http\Request $request) => redirect()->route('account.my-events', [...$request->query(), 'type' => 'training']))
            ->name('account.my-trainings')->defaults('breadcrumb', 'Мои мероприятия');
        Route::get('/leagues', [LeagueManagementController::class, 'myLeagues'])
            ->name('account.leagues.index')->defaults('breadcrumb', 'Мои лиги');
        // Role-driven entry points in MSKBA App. Functional screens are introduced
        // incrementally; legacy theme keeps its established account routes.
        foreach ([
            ['my-bookings', 'account.my-bookings', 'Бронирования', 'Запросы и бронирования площадок.'],
            ['venue-schedule', 'account.venue-schedule', 'Расписание', 'Календарь и доступность твоих площадок.'],
            ['my-tournaments', 'account.my-tournaments', 'Мои турниры', 'Турниры и твоя роль в них.'],
            ['referee-assignments', 'account.referee-assignments', 'Судейские назначения', 'Матчи, где требуется твоя работа судьи.'],
            ['statistics', 'account.statistics', 'Статистика', 'Матчи и данные, с которыми ты работаешь.'],
            ['my-materials', 'account.my-materials', 'Мои материалы', 'Твои публикации, фотографии и видео.'],
        ] as [$path, $name, $heading, $subtitle]) {
            Route::get('/'.$path, function () use ($heading, $subtitle) {
                if (app(ThemeResolver::class)->active() !== 'mskba_app') {
                    return redirect()->route('account');
                }

                return ThemeResolver::page('account.role-section', compact('heading', 'subtitle'));
            })->name($name)->defaults('breadcrumb', $heading);
        }
        Route::get('/wallet', AccountWalletController::class)
            ->name('account.wallet')
            ->defaults('breadcrumb', 'Кошелёк');
        Route::get('/wallet/transfer-recipients', WalletTransferRecipientSearchController::class)
            ->middleware('throttle:60,1')
            ->name('account.wallet.transfer-recipients');
        Route::post('/wallet/transfer-requests', WalletTransferRequestController::class)
            ->middleware('throttle:5,1')
            ->name('account.wallet.transfer-requests.store');
        Route::post('/wallet/transfers', WalletTransferController::class)
            ->middleware('throttle:20,1')
            ->name('account.wallet.transfers.store');
        Route::post('/wallet/bonus-grants', SuperadminWalletBonusGrantController::class)
            ->middleware('throttle:5,1')
            ->name('account.wallet.bonus-grants.store');
        Route::delete('/', DeleteOwnAccountController::class)
            ->name('account.destroy');
        Route::post('/avatar', AccountAvatarController::class)
            ->middleware('throttle:10,1')
            ->name('account.avatar.store');
        Route::patch('/avatar/{avatar}/active', ActivateAccountAvatarController::class)
            ->middleware('throttle:20,1')
            ->whereNumber('avatar')
            ->name('account.avatar.activate');
        Route::delete('/avatar/{avatar}', DeleteAccountAvatarController::class)
            ->middleware('throttle:20,1')
            ->whereNumber('avatar')
            ->name('account.avatar.destroy');
        Route::post('/profile/change-requests', [ProfileChangeRequestController::class, 'store'])
            ->middleware('throttle:10,1')->name('account.profile-change-requests.store');
        Route::post('/profile/change-requests/{profileChangeRequest}/cancel', [ProfileChangeRequestController::class, 'cancel'])
            ->middleware('throttle:10,1')->name('account.profile-change-requests.cancel');
        Route::get('/confirmation', [AccountController::class, 'confirmation'])
            ->name('account.confirmation')
            ->defaults('breadcrumb', 'Подтверждение аккаунта');
        Route::post('/confirmation', [AccountController::class, 'completeConfirmation'])
            ->name('account.confirmation.complete');
        Route::post('/confirmation/contact', [AccountController::class, 'storeConfirmationContact'])
            ->name('account.confirmation.contact.store');
        Route::post('/confirmation/contacts/{contact}/verification', [AccountController::class, 'startConfirmationContactVerification'])
            ->middleware('throttle:10,1')
            ->name('account.confirmation.contacts.verification.store');
        Route::post('/confirmation/contacts/{contact}/verification/confirm', [AccountController::class, 'confirmConfirmationContactVerification'])
            ->middleware('throttle:20,1')
            ->name('account.confirmation.contacts.verification.confirm');
        Route::get('/roles', [AccountParticipationRolesController::class, 'index'])
            ->name('account.roles')
            ->defaults('breadcrumb', 'Роли в проекте');
        Route::patch('/roles', [AccountParticipationRolesController::class, 'update'])
            ->name('account.roles.update');
        Route::patch('/roles/{role}', [AccountParticipationRolesController::class, 'updateOne'])
            ->name('account.roles.update-one');
        Route::get('/participation/{role}', [AccountController::class, 'participationRole'])
            ->name('account.participation-role');
        Route::get('/participation/player/logos', [PlayerGenerationLogoController::class, 'index'])->name('account.player-character.logos.index');
        Route::post('/participation/player/logos', [PlayerGenerationLogoController::class, 'store'])->middleware('throttle:6,1')->name('account.player-character.logos.store');
        Route::get('/participation/player/logos/{media}/image', [PlayerGenerationLogoController::class, 'show'])->name('account.player-character.logos.show');
        Route::delete('/participation/player/logos/{media}', [PlayerGenerationLogoController::class, 'destroy'])->middleware('throttle:10,1')->name('account.player-character.logos.destroy');
        Route::patch('/participation/player/profile', UpdatePlayerProfileController::class)
            ->name('account.player-profile.update');
        Route::post('/participation/player/confirmation', ConfirmPlayerProfileController::class)
            ->middleware('throttle:10,1')->name('account.player.confirm');
        Route::get('/participation/player/face-reference/{slot}', PlayerCharacterFaceReferencePreviewController::class)
            ->where('slot', 'front|left|right')
            ->name('account.player-character.face-reference');
        Route::get('/participation/player/generations/{generation}', PlayerCharacterGenerationStatusController::class)
            ->name('account.player-character.generations.show');
        Route::get('/participation/player/generations/{generation}/image', PlayerCharacterGenerationImageController::class)
            ->name('account.player-character.generations.image');
        Route::get('/settings', [AccountController::class, 'settings'])->name('account.settings.overview')->defaults('breadcrumb', 'Настройки');
        Route::get('/settings/general', [AccountController::class, 'settings'])->name('account.settings')->defaults('breadcrumb', 'Настройки');
        Route::get('/settings/interface', [\App\Modules\Identity\Presentation\Http\Controllers\AccountInterfaceSettingsController::class, 'index'])
            ->name('account.settings.interface')->defaults('breadcrumb', 'Интерфейс');
        Route::patch('/settings/interface', [\App\Modules\Identity\Presentation\Http\Controllers\AccountInterfaceSettingsController::class, 'update'])
            ->middleware('throttle:20,1')->name('account.settings.interface.update');
        Route::patch('/settings/homepage', UpdateHomepagePreferenceController::class)
            ->middleware('throttle:12,1')->name('account.settings.homepage.update');
        Route::patch('/settings/appearance', UpdateDesignThemePreferenceController::class)
            ->middleware('throttle:12,1')->name('account.settings.appearance.update');
        Route::put('/settings/password', UpdateAccountPasswordController::class)
            ->middleware('throttle:10,1')
            ->name('account.settings.password.update');
        Route::post('/settings/transfer-request-privacy', UpdateWalletTransferRequestPrivacyController::class)
            ->middleware('throttle:15,1')
            ->name('account.settings.transfer-request-privacy.update');
        Route::put('/settings/notifications', UpdateAccountNotificationSettingsController::class)
            ->middleware('throttle:12,1')
            ->name('account.settings.notifications.update');
        Route::get('/settings/privacy', [AccountController::class, 'settings'])->name('account.settings.privacy')->defaults('breadcrumb', 'Приватность');
        Route::put('/settings/privacy', UpdateAccountPrivacySettingsController::class)
            ->middleware('throttle:20,1')
            ->name('account.settings.privacy.update');
        Route::get('/settings/privacy/users', SearchPrivacyUsersController::class)
            ->middleware('throttle:60,1')
            ->name('account.settings.privacy.users');
        Route::get('/notifications', [AccountController::class, 'notifications'])->name('account.notifications')->defaults('breadcrumb', 'Сообщения');
        Route::get('/notifications/rail', AccountConversationRailController::class)->middleware('throttle:30,1')->name('account.notifications.rail');
        Route::get('/notifications/direct/test/users', [DirectMessagesController::class, 'testCandidates'])->middleware('throttle:30,1')->name('account.notifications.direct.test.users');
        Route::get('/notifications/users/{user}/message-access', [DirectMessagesController::class, 'access'])
            ->middleware('throttle:60,1')->name('account.notifications.direct.access');
        Route::post('/notifications/users/{user}/messages', [DirectMessagesController::class, 'send'])
            ->middleware('throttle:direct-messages')->name('account.notifications.direct.send');
        Route::get('/notifications/threads/game-invitation/{context}', [\App\Modules\Event\Presentation\Http\Controllers\GameInvitationThreadController::class, 'show'])->whereNumber('context')->name('account.notifications.threads.game-invitation')->defaults('breadcrumb', 'Приглашение на игру');
        Route::patch('/notifications/threads/game-invitation/{context}/read', [\App\Modules\Event\Presentation\Http\Controllers\GameInvitationThreadController::class, 'read'])->whereNumber('context')->middleware('throttle:60,1')->name('account.notifications.threads.game-invitation.read');
        Route::get('/notifications/threads/game-invitation/{context}/state', [\App\Modules\Event\Presentation\Http\Controllers\GameInvitationThreadController::class, 'state'])->whereNumber('context')->middleware('throttle:60,1')->name('account.notifications.threads.game-invitation.state');
        Route::post('/notifications/threads/game-invitation/{context}/messages', [\App\Modules\Event\Presentation\Http\Controllers\GameInvitationThreadController::class, 'message'])->whereNumber('context')->middleware('throttle:20,1')->name('account.notifications.threads.game-invitation.messages');
        Route::post('/notifications/threads/game-invitation/{context}/admissions/{admission}/notify-teammates', [\App\Modules\Event\Presentation\Http\Controllers\GameInvitationThreadController::class, 'notifyTeammates'])->whereNumber(['context', 'admission'])->middleware('throttle:10,1')->name('account.notifications.threads.game-invitation.notify-teammates');
        Route::post('/notifications/threads/game-invitation/{context}/admissions/{admission}/respond', [\App\Modules\Event\Presentation\Http\Controllers\GameInvitationThreadController::class, 'respond'])->whereNumber(['context', 'admission'])->middleware('throttle:20,1')->name('account.notifications.threads.game-invitation.respond');
        Route::get('/notifications/threads/profile/{changeRequest}', [ProfileRequestThreadController::class, 'show'])->name('account.notifications.threads.profile')->defaults('breadcrumb', 'Изменение данных');
        Route::get('/notifications/threads/profile/{changeRequest}/history', [ProfileRequestThreadController::class, 'history'])->middleware('throttle:60,1')->name('account.notifications.threads.profile.history');
        Route::patch('/notifications/threads/profile/{changeRequest}/read', [ProfileRequestThreadController::class, 'read'])->middleware('throttle:60,1')->name('account.notifications.threads.profile.read');
        Route::post('/notifications/threads/profile/{changeRequest}/rescue', [ProfileRequestThreadController::class, 'rescue'])->middleware('throttle:10,1')->name('account.notifications.threads.profile.rescue');
        Route::post('/notifications/threads/profile/{changeRequest}/claim', [ProfileRequestThreadController::class, 'claim'])->middleware('throttle:10,1')->name('account.notifications.threads.profile.claim');
        Route::get('/notifications/threads/profile/{changeRequest}/candidates', [ProfileRequestThreadController::class, 'candidates'])->middleware('throttle:30,1')->name('account.notifications.threads.profile.candidates');
        Route::post('/notifications/threads/profile/{changeRequest}/invite', [ProfileRequestThreadController::class, 'invite'])->middleware('throttle:10,1')->name('account.notifications.threads.profile.invite');
        Route::post('/notifications/threads/profile/{changeRequest}/transfer', [ProfileRequestThreadController::class, 'transfer'])->middleware('throttle:10,1')->name('account.notifications.threads.profile.transfer');
        Route::post('/notifications/threads/profile/{changeRequest}/remove', [ProfileRequestThreadController::class, 'remove'])->middleware('throttle:10,1')->name('account.notifications.threads.profile.remove');
        Route::post('/notifications/threads/profile/{changeRequest}/messages', [ProfileRequestThreadController::class, 'message'])->middleware('throttle:20,1')->name('account.notifications.threads.profile.messages');
        // Operator-service conversations are distinct from personal DMs.
        Route::get('/notifications/threads/operator/{conversation}', [OperatorConversationsController::class, 'show'])
            ->name('account.notifications.threads.operator')->defaults('breadcrumb', 'Диалог с оператором');
        Route::get('/notifications/threads/operator/{conversation}/history', [OperatorConversationsController::class, 'history'])
            ->middleware('throttle:60,1')->name('account.notifications.threads.operator.history');
        Route::get('/notifications/threads/operator/{conversation}/state', [OperatorConversationsController::class, 'state'])
            ->middleware('throttle:30,1')->name('account.notifications.threads.operator.state');
        Route::patch('/notifications/threads/operator/{conversation}/read', [OperatorConversationsController::class, 'read'])
            ->name('account.notifications.threads.operator.read');
        Route::post('/notifications/threads/operator/{conversation}/messages', [OperatorConversationsController::class, 'send'])
            ->middleware('throttle:direct-messages')->name('account.notifications.threads.operator.messages');
        Route::get('/notifications/threads/direct/{conversation}', [DirectMessagesController::class, 'show'])
            ->name('account.notifications.threads.direct')->defaults('breadcrumb', 'Личная переписка');
        Route::post('/notifications/users/{user}/block', [DirectMessagesController::class, 'block'])->middleware('throttle:10,1')->name('account.notifications.direct.block');
        Route::delete('/notifications/users/{user}/block', [DirectMessagesController::class, 'unblock'])->middleware('throttle:10,1')->name('account.notifications.direct.unblock');
        Route::get('/notifications/threads/direct/{conversation}/state', [DirectMessagesController::class, 'state'])->name('account.notifications.threads.direct.state');
        Route::get('/notifications/threads/direct/{conversation}/history', [DirectMessagesController::class, 'history'])->middleware('throttle:60,1')->name('account.notifications.threads.direct.history');
        Route::patch('/notifications/threads/direct/{conversation}/read', [DirectMessagesController::class, 'read'])
            ->name('account.notifications.threads.direct.read');
        Route::middleware(['venue-rental-feature:rental_flow', 'venue-rental-feature:conversations'])->group(function (): void {
            $bookingChat = \App\Modules\Notification\Presentation\Http\Controllers\AccountBookingConversationsController::class;
            Route::get('/notifications/threads/booking/{venueBooking}', [$bookingChat, 'booking'])
                ->name('account.notifications.threads.booking')->defaults('breadcrumb', 'Переписка по бронированию');
            Route::patch('/notifications/threads/booking/{venueBooking}/read', [$bookingChat, 'readBooking'])
                ->middleware('throttle:60,1')->name('account.notifications.threads.booking.read');
            Route::get('/notifications/threads/pre-request/{preRequest}', [$bookingChat, 'preRequest'])
                ->name('account.notifications.threads.pre-request')->defaults('breadcrumb', 'Переписка по предзаявке');
            Route::get('/notifications/threads/pre-request/{preRequest}/messages', [$bookingChat, 'preRequestMessages'])
                ->middleware('throttle:60,1')->name('account.notifications.threads.pre-request.messages');
            Route::patch('/notifications/threads/pre-request/{preRequest}/read', [$bookingChat, 'readPreRequest'])
                ->middleware('throttle:60,1')->name('account.notifications.threads.pre-request.read');
        });
        Route::get('/notifications/threads/team/{joinRequest}', [AccountConversationsController::class, 'team'])
            ->name('account.notifications.threads.team')->defaults('breadcrumb', 'Переписка по заявке');
        Route::get('/notifications/threads/team/{joinRequest}/state', [AccountConversationsController::class, 'stateTeam'])
            ->middleware('throttle:30,1')->name('account.notifications.threads.team.state');
        Route::post('/notifications/threads/team/{joinRequest}/messages', [AccountConversationsController::class, 'sendTeam'])
            ->middleware('throttle:20,1')->name('account.notifications.threads.team.messages');
        Route::patch('/notifications/threads/team/{joinRequest}/read', [AccountConversationsController::class, 'readTeam'])
            ->name('account.notifications.threads.team.read');
        $duplicateChat = \App\Modules\Identity\Presentation\Http\Controllers\UserDuplicateVerificationController::class;
        Route::get('/notifications/threads/duplicate-verification/{thread}', [$duplicateChat, 'show'])->whereNumber('thread')->name('account.notifications.threads.duplicate-verification');
        Route::get('/notifications/threads/duplicate-verification/{thread}/state', [$duplicateChat, 'state'])->whereNumber('thread')->middleware('throttle:90,1')->name('account.notifications.threads.duplicate-verification.state');
        Route::post('/notifications/threads/duplicate-verification/{thread}/messages', [$duplicateChat, 'message'])->whereNumber('thread')->middleware('throttle:20,1')->name('account.notifications.threads.duplicate-verification.messages');
        Route::post('/notifications/threads/duplicate-verification/{thread}/confirm', [$duplicateChat, 'confirm'])->whereNumber('thread')->middleware('throttle:10,1')->name('account.notifications.threads.duplicate-verification.confirm');
        Route::patch('/notifications/threads/duplicate-verification/{thread}/read', [$duplicateChat, 'read'])->whereNumber('thread')->middleware('throttle:60,1')->name('account.notifications.threads.duplicate-verification.read');
        Route::get('/notifications/support/start', [SupportTicketsController::class, 'start'])->name('account.notifications.support.start');
        Route::post('/notifications/support', [SupportTicketsController::class, 'store'])->middleware('throttle:5,1')->name('account.notifications.support.store');
        Route::get('/notifications/threads/support/{ticket}', [SupportTicketsController::class, 'show'])->name('account.notifications.threads.support')->defaults('breadcrumb', 'Техподдержка');
        Route::get('/notifications/threads/support/{ticket}/history', [SupportTicketsController::class, 'history'])->middleware('throttle:60,1')->name('account.notifications.threads.support.history');
        Route::get('/notifications/threads/support/{ticket}/state', [SupportTicketsController::class, 'state'])->middleware('throttle:30,1')->name('account.notifications.threads.support.state');
        Route::patch('/notifications/threads/support/{ticket}/read', [SupportTicketsController::class, 'read'])->name('account.notifications.threads.support.read');
        Route::post('/notifications/threads/support/{ticket}/messages', [SupportTicketsController::class, 'message'])->middleware('throttle:20,1')->name('account.notifications.threads.support.messages');
        Route::post('/notifications/threads/support/{ticket}/claim', [SupportTicketsController::class, 'claim'])->middleware('throttle:10,1')->name('account.notifications.threads.support.claim');
        Route::post('/notifications/threads/support/{ticket}/transfer', [SupportTicketsController::class, 'transfer'])->middleware('throttle:10,1')->name('account.notifications.threads.support.transfer');
        Route::post('/notifications/threads/support/{ticket}/close', [SupportTicketsController::class, 'close'])->middleware('throttle:10,1')->name('account.notifications.threads.support.close');
        Route::post('/notifications/threads/support/{ticket}/reopen', [SupportTicketsController::class, 'reopen'])->middleware('throttle:10,1')->name('account.notifications.threads.support.reopen');
        Route::get('/notifications/threads/system/history', [AccountConversationsController::class, 'historySystem'])->middleware('throttle:60,1')->name('account.notifications.threads.system.history');
        Route::patch('/notifications/threads/system/read', [AccountConversationsController::class, 'readSystem'])
            ->name('account.notifications.threads.system.read');
        Route::get('/notifications/threads/system', [AccountController::class, 'systemNotificationConversation'])
            ->name('account.notifications.threads.system')->defaults('breadcrumb', 'Система MSKBA');
        Route::get('/notifications/popover/notice/{id}', [NotificationPopoverController::class, 'notice'])
            ->whereNumber('id')->middleware('throttle:20,1')->name('account.notifications.popover.notice');
        Route::get('/notifications/popover/{kind}/{id}', NotificationPopoverController::class)
            ->where('kind', 'support|direct|operator')->whereNumber('id')
            ->middleware('throttle:30,1')->name('account.notifications.popover');
        Route::get('/notifications/new', [AccountController::class, 'newNotifications'])
            ->name('account.notifications.new');
        Route::patch('/notifications/read-all', [AccountController::class, 'readAllNotifications'])
            ->name('account.notifications.read-all');
        Route::patch('/notifications/{notification}/read', [AccountController::class, 'readNotification'])
            ->name('account.notifications.read');
        Route::get('/contacts', [AccountController::class, 'contacts'])->name('account.contacts');
        Route::post('/contacts', [AccountController::class, 'storeContact'])->name('account.contacts.store');
        Route::post('/contacts/provider-emulation', EmulateSocialContactController::class)
            ->middleware('throttle:12,1')->name('account.contacts.provider-emulation');
        Route::patch('/contacts/{contact}/primary', [AccountController::class, 'setPrimaryContact'])
            ->name('account.contacts.primary');
        Route::delete('/contacts/{contact}', [AccountController::class, 'destroyContact'])
            ->name('account.contacts.destroy');
        Route::post('/contacts/{contact}/verification', [AccountController::class, 'startContactVerification'])
            ->middleware('throttle:10,1')
            ->name('account.contacts.verification.store');
        Route::post('/contacts/{contact}/verification/confirm', [AccountController::class, 'confirmContactVerification'])
            ->middleware('throttle:20,1')
            ->name('account.contacts.verification.confirm');
        Route::post('/backoffice-contracts/{contract}/verification', [BackofficeContractVerificationController::class, 'review'])
            ->whereNumber('contract')->middleware('throttle:10,1')->name('backoffice.contracts.verification.review');
        Route::post('/contracts/agent-agreements/{agreement}/accept', [\App\Modules\Contract\Presentation\Http\Controllers\AccountAgentAgreementController::class, 'accept'])
            ->whereNumber('agreement')->middleware('throttle:10,1')->name('account.agent-agreements.accept');
        Route::post('/contracts/agent-agreements/{agreement}/decline', [\App\Modules\Contract\Presentation\Http\Controllers\AccountAgentAgreementController::class, 'decline'])
            ->whereNumber('agreement')->middleware('throttle:10,1')->name('account.agent-agreements.decline');
        Route::get('/connections', [\App\Modules\Identity\Presentation\Http\Controllers\AccountConnectionsController::class, 'index'])
            ->middleware('throttle:60,1')->name('account.connections')->defaults('breadcrumb', 'Мои связи');
        Route::delete('/connections/{peer}', [\App\Modules\Identity\Presentation\Http\Controllers\AccountConnectionsController::class, 'remove'])
            ->whereNumber('peer')->middleware('throttle:10,1')->name('account.connections.remove');
        Route::get('/invitations', [\App\Modules\Invitation\Presentation\Http\Controllers\UserInvitationWorkspaceController::class, 'index'])
            ->middleware('throttle:60,1')->name('account.invitations')->defaults('breadcrumb', 'Мои приглашения');
        Route::post('/invitations/friends', [\App\Modules\Invitation\Presentation\Http\Controllers\UserInvitationWorkspaceController::class, 'issueFriend'])
            ->middleware('throttle:10,1')->name('account.invitations.friends.store');
        Route::get('/invitations/{invitation}', [\App\Modules\Invitation\Presentation\Http\Controllers\UserInvitationWorkspaceController::class, 'show'])
            ->whereUuid('invitation')->middleware('throttle:60,1')->name('account.invitations.show')->defaults('breadcrumb', 'Приглашение');
        Route::post('/invitations/{invitation}/messages', [\App\Modules\Invitation\Presentation\Http\Controllers\UserInvitationWorkspaceController::class, 'sendMessage'])
            ->whereUuid('invitation')->middleware('throttle:15,1')->name('account.invitations.messages.store');
        Route::post('/invitations/{invitation}/respond', [\App\Modules\Invitation\Presentation\Http\Controllers\UserInvitationWorkspaceController::class, 'respond'])
            ->whereUuid('invitation')->middleware('throttle:10,1')->name('account.invitations.respond');
        Route::get('/contracts', [AccountContractsWorkspaceController::class, 'index'])
            ->name('account.contracts')->defaults('breadcrumb', 'Мои контракты');
        // Must precede /contracts/{number}; this is the canonical venue collection.
        Route::get('/contracts/venues', [AccountContractsWorkspaceController::class, 'venues'])
            ->name('account.contracts.venues')->defaults('breadcrumb', 'Мои площадки');
        Route::get('/contracts/venues/{venue}', [AccountVenueContractCaseController::class, 'show'])
            ->whereNumber('venue')->name('account.venue-contracts.show')
            ->defaults('breadcrumb', 'Подтверждение полномочий');
        Route::post('/contracts/venues/{venue}/start', [AccountVenueContractCaseController::class, 'start'])
            ->whereNumber('venue')->middleware('throttle:5,1')->name('account.venue-contracts.start');
        Route::post('/contracts/{contract}/evidence', [ContractEvidenceController::class, 'store'])
            ->whereNumber('contract')->middleware('throttle:10,1')->name('account.contract-evidence.store');
        Route::get('/contracts/{contract}/evidence/{document}', [ContractEvidenceController::class, 'download'])
            ->whereNumber('contract')->whereNumber('document')->name('account.contract-evidence.download');
        Route::get('/contracts/memberships/{membership}/manage', [EntityContractController::class, 'show'])
            ->whereNumber('membership')->name('account.contracts.manage');
        Route::post('/contracts/memberships/{membership}/templates', [ContractTemplateController::class, 'store'])
            ->whereNumber('membership')->middleware('throttle:10,1')->name('account.contract-templates.store');
        Route::put('/contracts/memberships/{membership}/templates/{template}', [ContractTemplateController::class, 'update'])
            ->whereNumber('membership')->whereNumber('template')->middleware('throttle:10,1')->name('account.contract-templates.update');
        Route::delete('/contracts/memberships/{membership}/templates/{template}', [ContractTemplateController::class, 'destroy'])
            ->whereNumber('membership')->whereNumber('template')->name('account.contract-templates.destroy');
        Route::post('/contracts/memberships/{membership}/invite', [EntityContractController::class, 'invite'])
            ->whereNumber('membership')->middleware('throttle:10,1')->name('account.contracts.invite');
        Route::post('/contracts/memberships/{membership}/transfer', [EntityContractController::class, 'transfer'])
            ->whereNumber('membership')->middleware('throttle:5,1')->name('account.contracts.transfer');
        Route::post('/contracts/memberships/{membership}/respond', [EntityContractController::class, 'respond'])
            ->whereNumber('membership')->middleware('throttle:10,1')->name('account.contracts.respond');
        Route::post('/contracts/{contract}/revisions/{revision}/respond', [EntityContractController::class, 'respondRevision'])
            ->whereNumber('contract')->whereNumber('revision')->middleware('throttle:10,1')->name('account.contracts.revisions.respond');
        Route::delete('/contracts/memberships/{membership}/delegates/{target}', [EntityContractController::class, 'revoke'])
            ->whereNumber('membership')->whereNumber('target')->name('account.contracts.revoke');
        Route::get('/contracts/{number}', [AccountController::class, 'contract'])
            ->name('account.contracts.show');
        Route::get('/teams', AccountTeamsController::class)->name('account.teams')->defaults('breadcrumb', 'Мои команды');
        Route::prefix('sections')->group(function () {
            Route::get('/', [AccountSportsSectionController::class, 'index'])->name('account.sports-sections.index')->defaults('breadcrumb', 'Мои секции');
            Route::get('/create', [AccountSportsSectionController::class, 'create'])->withoutMiddleware('auth')->name('account.sports-sections.create');
            Route::post('/', [AccountSportsSectionController::class, 'store'])->name('account.sports-sections.store');
            Route::get('/{sportsSection}/edit', [AccountSportsSectionController::class, 'edit'])->name('account.sports-sections.edit');
            Route::put('/{sportsSection}', [AccountSportsSectionController::class, 'update'])->name('account.sports-sections.update');
            Route::get('/{sportsSection}/candidates', SportsSectionCandidateController::class)->middleware('throttle:60,1')->name('account.sports-sections.candidates');

            Route::post('/{sportsSection}/coaches', [SportsSectionPeopleController::class, 'addCoach'])->name('account.sports-sections.coaches.store');
            Route::put('/{sportsSection}/coaches/{membership}/permissions', [SportsSectionPeopleController::class, 'permissions'])->whereNumber('membership')->name('account.sports-sections.coaches.permissions');
            Route::patch('/{sportsSection}/coaches/{membership}/head-coach', [SportsSectionPeopleController::class, 'headCoach'])->whereNumber('membership')->name('account.sports-sections.coaches.head-coach');
            Route::delete('/{sportsSection}/coaches/{membership}', [SportsSectionPeopleController::class, 'removeCoach'])->whereNumber('membership')->name('account.sports-sections.coaches.destroy');
            Route::post('/{sportsSection}/trainees', [SportsSectionPeopleController::class, 'addTrainee'])->name('account.sports-sections.trainees.store');
            Route::post('/{sportsSection}/trainee-invitations', [SportsSectionPeopleController::class, 'inviteTrainee'])->middleware('throttle:10,1')->name('account.sports-sections.trainees.invite');
            Route::patch('/{sportsSection}/trainees/{membership}/deactivate', [SportsSectionPeopleController::class, 'deactivateTrainee'])->whereNumber('membership')->name('account.sports-sections.trainees.deactivate');

            Route::post('/{sportsSection}/plans', [SportsSectionResourceController::class, 'addPlan'])->name('account.sports-sections.plans.store');
            Route::patch('/{sportsSection}/plans/{plan}', [SportsSectionResourceController::class, 'togglePlan'])->whereNumber('plan')->name('account.sports-sections.plans.toggle');
            Route::post('/{sportsSection}/contacts', [SportsSectionResourceController::class, 'addContact'])->name('account.sports-sections.contacts.store');
            Route::delete('/{sportsSection}/contacts/{contact}', [SportsSectionResourceController::class, 'deleteContact'])->whereNumber('contact')->name('account.sports-sections.contacts.destroy');
            Route::post('/{sportsSection}/photos', [SportsSectionResourceController::class, 'addPhoto'])->name('account.sports-sections.photos.store');
            Route::patch('/{sportsSection}/photos/{photo}/featured', [SportsSectionResourceController::class, 'featurePhoto'])->whereNumber('photo')->name('account.sports-sections.photos.feature');
            Route::delete('/{sportsSection}/photos/{photo}', [SportsSectionResourceController::class, 'deletePhoto'])->whereNumber('photo')->name('account.sports-sections.photos.destroy');

            Route::post('/{sportsSection}/sessions', [TrainingSessionController::class, 'store'])->name('account.sports-sections.sessions.store');
            Route::put('/{sportsSection}/sessions/{session}', [TrainingSessionController::class, 'update'])->whereNumber('session')->name('account.sports-sections.sessions.update');
            Route::patch('/{sportsSection}/sessions/{session}/status', [TrainingSessionController::class, 'transition'])->whereNumber('session')->name('account.sports-sections.sessions.transition');
            Route::post('/{sportsSection}/sessions/{session}/event', [TrainingSessionController::class, 'linkEvent'])->whereNumber('session')->name('account.sports-sections.sessions.event');
            Route::post('/{sportsSection}/sessions/{session}/participants', [TrainingSessionController::class, 'addParticipant'])->whereNumber('session')->name('account.sports-sections.sessions.participants.store');
            Route::delete('/{sportsSection}/sessions/{session}/participants/{participant}', [TrainingSessionController::class, 'removeParticipant'])->whereNumber('session')->whereNumber('participant')->name('account.sports-sections.sessions.participants.destroy');
            Route::post('/{sportsSection}/sessions/{session}/coaches', [TrainingSessionController::class, 'addCoach'])->whereNumber('session')->name('account.sports-sections.sessions.coaches.store');
            Route::delete('/{sportsSection}/sessions/{session}/coaches/{coach}', [TrainingSessionController::class, 'removeCoach'])->whereNumber('session')->whereNumber('coach')->name('account.sports-sections.sessions.coaches.destroy');
        });
        Route::get('/venues/{venue}/group-offers', [VenueGroupOfferController::class, 'index'])
            ->whereNumber('venue')->name('account.venues.group-offers.index');
        Route::post('/venues/{venue}/group-offers', [VenueGroupOfferController::class, 'store'])
            ->middleware('throttle:10,1')->whereNumber('venue')
            ->name('account.venues.group-offers.store');
        Route::post('/venues/{venue}/group-offers/{offer}/{action}', [VenueGroupOfferController::class, 'transition'])
            ->middleware('throttle:20,1')->whereNumber('venue')->whereNumber('offer')
            ->where('action', 'publish|pause|revoke')->name('account.venues.group-offers.transition');
        // Backwards-compatible alias for saved links; only /contracts/venues is canonical.
        Route::get('/venues', fn () => redirect()->route('account.contracts.venues', request()->query(), 302))
            ->name('account.venues')
            ->defaults('breadcrumb', 'Мои площадки');
        Route::get('/venues/{venue}/event-interests', [VenueEventInterestController::class, 'index'])
            ->whereNumber('venue')->middleware('auth')->name('account.venues.interests.index');

        Route::prefix('venues/{venue}/commercial-memberships')
            ->middleware('venue-rental-feature:rental_flow')
            ->whereNumber('venue')
            ->group(function () {
                Route::get('/', [VenueCommercialMembershipController::class, 'index'])->name('account.venues.commercial-memberships.index');
                Route::get('/candidates', [VenueCommercialMembershipController::class, 'candidates'])->middleware('throttle:60,1')->name('account.venues.commercial-memberships.candidates');
                Route::post('/', [VenueCommercialMembershipController::class, 'store'])->name('account.venues.commercial-memberships.store');
                Route::put('/{membership}', [VenueCommercialMembershipController::class, 'update'])->whereNumber('membership')->name('account.venues.commercial-memberships.update');
                Route::delete('/{membership}', [VenueCommercialMembershipController::class, 'destroy'])->whereNumber('membership')->name('account.venues.commercial-memberships.destroy');
            });
        Route::middleware('venue-rental-feature:rental_flow')->group(function () {
            Route::get('/venues/{venue}/booking-policy', [VenueBookingPolicyController::class, 'edit'])
                ->whereNumber('venue')
                ->name('account.venues.booking-policy.edit');
            Route::put('/venues/{venue}/booking-policy', [VenueBookingPolicyController::class, 'update'])
                ->whereNumber('venue')
                ->name('account.venues.booking-policy.update');
            Route::post('/venues/{venue}/calendar-prices', [VenueBookingPolicyController::class, 'storeCalendarPrice'])
                ->whereNumber('venue')
                ->name('account.venues.calendar-prices.store');
            Route::delete('/venues/{venue}/calendar-prices/{price}', [VenueBookingPolicyController::class, 'destroyCalendarPrice'])
                ->whereNumber('venue')->whereNumber('price')
                ->name('account.venues.calendar-prices.destroy');
            Route::get('/venues/{venue}/special-terms', [VenueSpecialTermsController::class, 'index'])
                ->whereNumber('venue')->name('account.venues.special-terms.index');
            Route::post('/venues/{venue}/special-terms', [VenueSpecialTermsController::class, 'store'])
                ->whereNumber('venue')->name('account.venues.special-terms.store');
            Route::post('/venues/{venue}/special-terms/preview', [VenueSpecialTermsController::class, 'preview'])
                ->whereNumber('venue')->name('account.venues.special-terms.preview');
            Route::post('/venues/{venue}/special-terms/{offer}/{action}', [VenueSpecialTermsController::class, 'transition'])
                ->whereNumber('venue')->whereNumber('offer')->whereIn('action', ['publish', 'pause', 'revoke'])
                ->name('account.venues.special-terms.transition');
            Route::get('/venues/{venue}/pricing-rules', [VenuePricingRuleController::class, 'index'])
                ->whereNumber('venue')->name('account.venues.pricing-rules.index');
            Route::post('/venues/{venue}/pricing-rules', [VenuePricingRuleController::class, 'save'])
                ->whereNumber('venue')->name('account.venues.pricing-rules.save');
            Route::post('/venues/{venue}/pricing-rules/preview', [VenuePricingRuleController::class, 'preview'])
                ->whereNumber('venue')->name('account.venues.pricing-rules.preview');
            Route::post('/venues/{venue}/pricing-rules/exclude', [VenuePricingRuleController::class, 'exclude'])
                ->whereNumber('venue')->name('account.venues.pricing-rules.exclude');
            Route::post('/venues/{venue}/pricing-rules/{rule}/publish', [VenuePricingRuleController::class, 'publish'])
                ->whereNumber('venue')->whereNumber('rule')->name('account.venues.pricing-rules.publish');
            Route::delete('/venues/{venue}/pricing-rules/{rule}', [VenuePricingRuleController::class, 'destroy'])
                ->whereNumber('venue')->whereNumber('rule')->name('account.venues.pricing-rules.destroy');
        });
        // Old account venue overview is no longer a separate workspace.
        // Keep its named URL for existing bookmarks, but redirect to the canonical contract list.
        Route::get('/venues/{alias}', fn () => redirect()->route('account.contracts.venues'))
            ->name('account.venues.show');
        Route::get('/venues/{alias}/edit', [VenueController::class, 'edit'])->name('account.venues.edit');
        Route::get('/venues/{alias}/conditions', [VenueConditionsController::class, 'edit'])->name('account.venues.conditions.edit')->defaults('breadcrumb', 'Условия');
        Route::put('/venues/{alias}/conditions', [VenueConditionsController::class, 'update'])->name('account.venues.conditions.update');
        Route::put('/venues/{alias}', [VenueController::class, 'update'])->name('account.venues.update');
        Route::put('/venues/{alias}/metro', [VenueMetroStationController::class, 'update'])
            ->name('account.venues.metro.update');
        Route::get('/venues/{alias}/status', [VenueController::class, 'status'])
            ->name('account.venues.status')
            ->defaults('breadcrumb', 'Модерация площадки');
        Route::get('/venues/{alias}/moderation-state', [VenueController::class, 'moderationState'])
            ->name('account.venues.moderation.state');
        Route::post('/venues/{alias}/moderation', [VenueController::class, 'submitModeration'])
            ->name('account.venues.moderation.submit');
        Route::post('/venues/{alias}/photos', [VenuePhotoController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('account.venues.photos.store');
        Route::patch('/venues/{alias}/photos/{photo}/active', [VenuePhotoController::class, 'activate'])
            ->middleware('throttle:20,1')
            ->whereNumber('photo')
            ->name('account.venues.photos.activate');
        Route::delete('/venues/{alias}/photos/{photo}', [VenuePhotoController::class, 'destroy'])
            ->middleware('throttle:20,1')
            ->whereNumber('photo')
            ->name('account.venues.photos.destroy');
        Route::get('/venues/{alias}/remove', [VenueController::class, 'remove'])->name('account.venues.remove');
        Route::get('/venues/{alias}/schedule', [AccountController::class, 'editVenueSchedule'])
            ->name('account.venues.schedule.edit');
        Route::put('/venues/{alias}/schedule', [AccountController::class, 'updateVenueSchedule'])
            ->name('account.venues.schedule.update');
    });
});

// Stable public image identity; the actual blob changes without editing Page Builder links.
Route::get('/media/site/{uuid}', [SiteMediaController::class, 'show'])
    ->whereUuid('uuid')->name('site-media.show');
Route::get('/media/site/{uuid}/lqip', [SiteMediaController::class, 'lqip'])
    ->whereUuid('uuid')->name('site-media.lqip');
Route::get('/backoffice/site-media/{uuid}/previous', [SiteMediaController::class, 'previous'])
    ->middleware('auth:web')->whereUuid('uuid')->name('site-media.previous');

// OpenAPI source is available only to confirmed, permitted Filament developers.
// Unlike /api/v1/*, this is NOT a public API route.
Route::get('/backoffice/rest-api/openapi.json',
    OpenApiDocumentController::class)
    ->middleware('auth:web')->name('backoffice.rest-api.openapi');

// MSKBA App account page. Existing legacy account routes remain unchanged.
Route::get('/account/subscriptions', function (ThemeResolver $themes) {
    abort_unless($themes->active() === 'mskba_app', 404);

    return ThemeResolver::page('account.play-interests', [
        'breadcrumbs' => [
            ['label' => 'Аккаунт', 'url' => route('account')],
            ['label' => 'Мои подписки', 'url' => null],
        ],
    ]);
})->middleware('auth:web')->name('play-intents.mine');

Route::get('/account/play-interests', fn () => redirect()->route('play-intents.mine', [], 301))
    ->middleware('auth:web')->name('play-intents.mine.legacy');

// Private, owner-scoped notes. Never share these responses in public caches.
Route::prefix('account/personal-notes')->name('personal-notes.')
    ->middleware('auth:web')->controller(\App\Modules\PersonalNotes\Presentation\Http\Controllers\PersonalNotesController::class)
    ->group(function (): void {
        Route::get('/note', 'show')->middleware('throttle:60,1')->name('show');
        Route::put('/note', 'update')->middleware('throttle:30,1')->name('update');
        Route::get('/tags', 'tags')->middleware('throttle:60,1')->name('tags');
        Route::get('/tag-options', 'tagOptions')->middleware('throttle:60,1')->name('tag-options');
        Route::post('/statuses', 'statuses')->middleware('throttle:60,1')->name('statuses');
        Route::get('/search', 'search')->middleware('throttle:60,1')->name('search');
    });

// Polymorphic favorites: guest cookie plus authenticated account, with reversible trash.
Route::get('/favorites/status',
    [FavoritesController::class, 'status'])
    ->middleware('throttle:60,1')->name('favorites.status');
Route::get('/favorites/venue-statuses',
    [FavoritesController::class, 'venueStatuses'])
    ->middleware('throttle:60,1')->name('favorites.venue-statuses');
Route::post('/favorites/toggle',
    [FavoritesController::class, 'toggle'])
    ->middleware('throttle:30,1')->name('favorites.toggle');
Route::post('/favorites/preferences',
    [FavoritesController::class, 'updatePreferences'])
    ->middleware('throttle:30,1')->name('favorites.preferences');
Route::get('/account/favorites/items',
    [FavoritesController::class, 'index'])
    ->middleware(['auth:web', 'throttle:60,1'])->name('favorites.items');
Route::get('/account/favorites/count',
    [FavoritesController::class, 'count'])
    ->middleware(['auth:web', 'throttle:60,1'])->name('favorites.count');

Route::get('/account/favorites', function (ThemeResolver $themes) {
    abort_unless($themes->active() === 'mskba_app', 404);

    return ThemeResolver::page('account.favorites', [
        'breadcrumbs' => [
            ['label' => 'Аккаунт', 'url' => route('account')],
            ['label' => 'Избранное', 'url' => null],
        ],
    ]);
})->middleware('auth:web')->name('favorites.mine');

// Task 286: JSON contract consumed by the venue and account UI. No extra public data.
// Keep this outside legacy theme templates and behind ordinary web CSRF/session auth.
Route::get('/play-intents/amenities',
    [PlayIntentController::class, 'amenities'])
    ->middleware('throttle:60,1')->name('play-intents.amenities');

Route::get('/account/subscription-channels',
    [VenueSubscriptionController::class, 'availability'])
    ->middleware(['auth:web', 'throttle:30,1'])->name('subscriptions.channels');
Route::patch('/account/venue-subscriptions/{venueSubscription}',
    [VenueSubscriptionController::class, 'update'])
    ->middleware(['auth:web', 'throttle:30,1'])->whereNumber('venueSubscription')
    ->name('venue-subscriptions.update');

Route::prefix('account/play-intents')->middleware(['auth:web', 'throttle:30,1'])->group(function (): void {
    $controller = PlayIntentController::class;
    Route::get('/', [$controller, 'index'])->name('play-intents.index');
    Route::post('/', [$controller, 'store'])->name('play-intents.store');
    Route::put('/{playIntent}', [$controller, 'update'])->whereNumber('playIntent')->name('play-intents.update');
    Route::patch('/{playIntent}/pause', [$controller, 'pause'])->whereNumber('playIntent')->name('play-intents.pause');
    Route::patch('/{playIntent}/resume', [$controller, 'resume'])->whereNumber('playIntent')->name('play-intents.resume');
    Route::patch('/{playIntent}/restore', [$controller, 'restore'])->whereNumber('playIntent')->name('play-intents.restore');
    Route::delete('/{playIntent}', [$controller, 'destroy'])->whereNumber('playIntent')->name('play-intents.destroy');
    Route::get('/{playIntent}/recommendations', [$controller, 'recommendations'])
        ->whereNumber('playIntent')->name('play-intents.recommendations');
    Route::get('/{playIntent}/slots', [$controller, 'slots'])
        ->whereNumber('playIntent')->name('play-intents.slots');
});

/*
 * Independent entity banners. Context selects the appropriate server-side
 * permission policy: Filament edit permission or delegated owner/editor access.
 */
Route::middleware('auth:web')
    ->prefix('entity-banners/{context}/{type}/{id}')
    ->where(['context' => 'account|backoffice', 'type' => 'league|season|tournament|team|venue|user', 'id' => '[0-9]+'])
    ->group(function (): void {
        Route::get('/source', [EntityBannerController::class, 'source'])
            ->name('entity-banners.source');
        Route::post('/', [EntityBannerController::class, 'update'])
            ->middleware('throttle:10,1')->name('entity-banners.update');
        Route::delete('/', [EntityBannerController::class, 'destroy'])
            ->middleware('throttle:10,1')->name('entity-banners.destroy');
    });

Route::middleware('auth:web')->group(function (): void {
    Route::get('/account/leagues/{league}/banner',
        [LeagueBannerManagementController::class, 'league'])
        ->whereNumber('league')->name('account.leagues.banner');
    Route::get('/account/leagues/{league}/seasons/{season}/banner',
        [LeagueBannerManagementController::class, 'season'])
        ->whereNumber('league')->whereNumber('season')->name('account.leagues.seasons.banner');
});

// Only run after ALL explicit routes (including routes in other files).
// Laravel prioritizes fallback routes after normal matching.
Route::fallback(function (Request $request, PageBuilderRenderer $renderer) {
    abort_unless($request->isMethod('GET') || $request->isMethod('HEAD'), 404);
    $slug = $request->path();
    abort_unless(preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) === 1, 404);

    return app(PageBuilderController::class)->dynamic($slug, $renderer);
})->name('page-builder.dynamic');


// Contextual invitation links. The token is only stored as a SHA-256 digest;
// never place it in logs, query strings or public invitation listings.
Route::get('/invites/continue', [\App\Modules\Invitation\Presentation\Http\Controllers\AccountInvitationController::class, 'show'])
    ->middleware('throttle:60,1')->name('account-invitations.continue');
Route::get('/invites/{token}', [\App\Modules\Invitation\Presentation\Http\Controllers\AccountInvitationController::class, 'entry'])
    ->middleware('throttle:60,1')->where('token', '[a-f0-9]{64}')
    ->name('account-invitations.show');
Route::post('/invites/continue/interest', [\App\Modules\Invitation\Presentation\Http\Controllers\AccountInvitationController::class, 'interest'])
    ->middleware('throttle:10,1')->name('account-invitations.interest');
Route::post('/invites/continue/decline', [\App\Modules\Invitation\Presentation\Http\Controllers\AccountInvitationController::class, 'decline'])
    ->middleware('throttle:10,1')->name('account-invitations.decline');
Route::post('/invites/continue/undo-decline', [\App\Modules\Invitation\Presentation\Http\Controllers\AccountInvitationController::class, 'undoDecline'])
    ->middleware(['auth', 'throttle:10,1'])->name('account-invitations.undo-decline');
Route::post('/invites/continue/register', [\App\Modules\Invitation\Presentation\Http\Controllers\AccountInvitationController::class, 'register'])
    ->middleware('throttle:5,1')->name('account-invitations.register');
Route::post('/invites/continue/accept', [\App\Modules\Invitation\Presentation\Http\Controllers\AccountInvitationController::class, 'accept'])
    ->middleware(['auth', 'throttle:10,1'])->name('account-invitations.accept');
Route::post('/invites/continue/resume', [\App\Modules\Invitation\Presentation\Http\Controllers\AccountInvitationController::class, 'resume'])
    ->middleware(['auth', 'throttle:10,1'])->name('account-invitations.resume');
Route::post('/invites/continue/confirmation', [\App\Modules\Invitation\Presentation\Http\Controllers\AccountInvitationController::class, 'confirmation'])
    ->middleware(['auth', 'throttle:10,1'])->name('account-invitations.confirmation');


// Shared source links first enter a token-free page. Only explicit POST issues a child.
Route::get('/event-shared-invites/continue', [\App\Modules\Invitation\Presentation\Http\Controllers\EventSharedInvitationController::class, 'show'])
    ->middleware('throttle:60,1')->name('event-shared-invitations.continue');
Route::post('/event-shared-invites/continue', [\App\Modules\Invitation\Presentation\Http\Controllers\EventSharedInvitationController::class, 'begin'])
    ->middleware('throttle:10,1')->block(10, 10)->name('event-shared-invitations.begin');
Route::get('/event-shared-invites/{token}', [\App\Modules\Invitation\Presentation\Http\Controllers\EventSharedInvitationController::class, 'entry'])
    ->where('token', '[a-f0-9]{64}')->middleware('throttle:60,1')->name('event-shared-invitations.show');

// Token-free continuation for individual external event invitations.
Route::get('/event-invites/continue', [\App\Modules\Invitation\Presentation\Http\Controllers\EventParticipationLinkController::class, 'show'])
    ->middleware('throttle:60,1')->name('event-invitations.continue')->defaults('breadcrumb', 'Приглашение на мероприятие');
Route::post('/event-invites/continue/begin', [\App\Modules\Invitation\Presentation\Http\Controllers\EventParticipationLinkController::class, 'begin'])
    ->middleware('throttle:10,1')->name('event-invitations.begin');
Route::post('/event-invites/continue/register', [\App\Modules\Invitation\Presentation\Http\Controllers\EventParticipationLinkController::class, 'register'])
    ->middleware('throttle:5,1')->name('event-invitations.register');
Route::post('/event-invites/telegram', [\App\Modules\Invitation\Presentation\Http\Controllers\EventParticipationLinkController::class, 'telegram'])
    ->middleware('throttle:5,1')->name('event-invitations.telegram');
Route::post('/event-invites/continue/confirmation', [\App\Modules\Invitation\Presentation\Http\Controllers\EventParticipationLinkController::class, 'confirmation'])
    ->middleware('throttle:10,1')->name('event-invitations.confirmation');
Route::post('/event-invites/continue/respond', [\App\Modules\Invitation\Presentation\Http\Controllers\EventParticipationLinkController::class, 'respond'])
    ->middleware(['auth', 'throttle:10,1'])->name('event-invitations.respond');

// An addressed invitation link redirects to its authenticated account detail.
Route::get('/event-invites/{token}', [\App\Modules\Invitation\Presentation\Http\Controllers\UserInvitationWorkspaceController::class, 'entry'])
    ->where('token', '[a-f0-9]{64}')->middleware('throttle:60,1')->name('event-invitations.show');

// Individual attendance links use the same token-free session/intent boundary.
Route::get('/attendance-invites/continue', [\App\Modules\Invitation\Presentation\Http\Controllers\EventAttendanceInvitationController::class, 'show'])
    ->middleware('throttle:60,1')->name('attendance-invitations.continue')->defaults('breadcrumb', 'Подтверждение фактического участия');
Route::get('/attendance-invites/{token}', [\App\Modules\Invitation\Presentation\Http\Controllers\EventAttendanceInvitationController::class, 'entry'])
    ->middleware('throttle:60,1')->where('token', '[a-f0-9]{64}')->name('attendance-invitations.show');
Route::post('/attendance-invites/continue/begin', [\App\Modules\Invitation\Presentation\Http\Controllers\EventAttendanceInvitationController::class, 'begin'])
    ->middleware('throttle:10,1')->name('attendance-invitations.begin');
Route::post('/attendance-invites/continue/register', [\App\Modules\Invitation\Presentation\Http\Controllers\EventAttendanceInvitationController::class, 'register'])
    ->middleware('throttle:5,1')->name('attendance-invitations.register');
Route::post('/attendance-invites/continue/confirmation', [\App\Modules\Invitation\Presentation\Http\Controllers\EventAttendanceInvitationController::class, 'confirmation'])
    ->middleware(['auth', 'throttle:10,1'])->name('attendance-invitations.confirmation');
Route::post('/attendance-invites/continue/accept', [\App\Modules\Invitation\Presentation\Http\Controllers\EventAttendanceInvitationController::class, 'accept'])
    ->middleware(['auth', 'throttle:10,1'])->name('attendance-invitations.accept');

Route::post('/backoffice/portal-contacts/save', \App\Http\Controllers\Backoffice\PortalContactSettingsController::class)
    ->middleware(['auth:web', 'throttle:10,1'])->name('backoffice.portal-contacts.save');

Route::post('/backoffice/social-integrations/{provider}/save', [\App\Http\Controllers\Backoffice\SocialIntegrationSettingsController::class, 'save'])
    ->whereIn('provider', ['telegram', 'vk'])->middleware(['auth:web', 'throttle:10,1'])
    ->name('backoffice.social-integrations.save');
Route::post('/backoffice/social-integrations/{provider}/check', [\App\Http\Controllers\Backoffice\SocialIntegrationSettingsController::class, 'check'])
    ->whereIn('provider', ['telegram', 'vk'])->middleware(['auth:web', 'throttle:10,1'])
    ->name('backoffice.social-integrations.check');


Route::post('/backoffice/social-integrations/vk/authorize', [\App\Http\Controllers\Backoffice\VkPublisherOAuthController::class, 'start'])
    ->middleware(['auth:web', 'throttle:5,1'])->name('backoffice.vk-publisher.authorize');
Route::post('/backoffice/social-integrations/vk/complete', [\App\Http\Controllers\Backoffice\VkPublisherOAuthController::class, 'complete'])
    ->middleware(['auth:web', 'throttle:10,1'])->name('backoffice.vk-publisher.complete');

// UI Studio: short-lived Filament access tickets, never anonymous.
Route::post('/backoffice/ui-studio/ticket', \App\Presentation\UiStudio\UiStudioTicketController::class)
    ->middleware(['auth', 'throttle:10,1'])->name('backoffice.ui-studio.ticket');

Route::post('/backoffice/user-duplicates/{candidate}/privileged-merge', \App\Http\Controllers\Backoffice\PrivilegedDuplicateMergeController::class)
    ->middleware(['auth:web', 'throttle:5,1'])->whereNumber('candidate')->name('backoffice.user-duplicates.privileged-merge');

Route::post('/backoffice/user-duplicates/manual-merge', \App\Http\Controllers\Backoffice\ManualGroupMergeController::class)
    ->middleware(['auth:web', 'throttle:5,1'])->name('backoffice.user-duplicates.manual-merge');
