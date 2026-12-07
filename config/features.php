<?php

return [
    // Enabled in all environments by default; publication is per active landing.
    // An explicit false remains an emergency kill switch; this does not authorize indexing.
    'venue_catalog_landings' => [
        'enabled' => (bool) env('FEATURE_VENUE_CATALOG_LANDINGS', true),
        // Independent, default-off release gate for search indexing and sitemap inclusion.
        'indexing' => (bool) env('FEATURE_VENUE_CATALOG_LANDING_INDEXING', false),
    ],
    // Temporary manual QA entry to personal chats. Not a general messenger feature.
    // Override explicitly with FEATURE_DIRECT_MESSAGE_TEST_ENTRY in any environment.
    'direct_messages' => [
        'test_entry' => (bool) env('FEATURE_DIRECT_MESSAGE_TEST_ENTRY', in_array(
            parse_url((string) env('APP_URL', ''), PHP_URL_HOST),
            ['localhost', '127.0.0.1', 'dev.mskba.ru'], true,
        )),
    ],
    // Enable only after the combined invitations/security/financial regression gate.
    'invitations' => [
        'event_attendance' => (bool) env('FEATURE_EVENT_ATTENDANCE_INVITATIONS', false),
        'event_participation' => (bool) env('FEATURE_EVENT_PARTICIPATION_INVITATIONS', false),
        'group_membership_workspace' => (bool) env('FEATURE_GROUP_INVITATION_WORKSPACE', false),
        'section_trainee' => (bool) env('FEATURE_SECTION_TRAINEE_INVITATIONS', false),
        'personal_friends' => (bool) env('FEATURE_PERSONAL_FRIEND_INVITATIONS', false),
        'connections_workspace' => (bool) env('FEATURE_CONNECTIONS_WORKSPACE', false),
        'directed_trust_privacy' => (bool) env('FEATURE_DIRECTED_TRUST_PRIVACY', false),
        'context_dialogs' => (bool) env('FEATURE_INVITATION_CONTEXT_DIALOGS', false),
        'mobile_api' => (bool) env('FEATURE_INVITATION_MOBILE_API', false),
        'mini_app' => (bool) env('FEATURE_INVITATION_MINI_APP', false),
        // Staged storage writer. Do not enable until block/unblock and privacy gates pass.
        'event_trust_recording' => (bool) env('FEATURE_EVENT_INVITATION_TRUST_RECORDING', false),
        'historical_game_corrections' => (bool) env('FEATURE_HISTORICAL_GAME_CORRECTIONS', false),
    ],
    'sports_sections' => [
        'enabled' => (bool) env('FEATURE_SPORTS_SECTIONS', true),
    ],
    'venue_rental' => [
        // Enable only after the special terms regression suite and review.
        'special_terms' => (bool) env('FEATURE_VENUE_RENTAL_SPECIAL_TERMS', false),
        // New contracts only; enabled on staging for acceptance, never on production by default.
        'external_holds' => (bool) env('FEATURE_VENUE_RENTAL_EXTERNAL_HOLDS',
            parse_url((string) env('APP_URL', ''), PHP_URL_HOST) === 'dev.mskba.ru'),
        'invoices' => (bool) env('FEATURE_VENUE_RENTAL_INVOICES',
            parse_url((string) env('APP_URL', ''), PHP_URL_HOST) === 'dev.mskba.ru'),
        'rental_flow' => (bool) env('FEATURE_VENUE_RENTAL_FLOW', false),
        'coordination' => (bool) env('FEATURE_VENUE_RENTAL_COORDINATION', false),
        'external_payment' => (bool) env('FEATURE_VENUE_RENTAL_EXTERNAL_PAYMENT', false),
        'attendance_v2' => (bool) env('FEATURE_VENUE_RENTAL_ATTENDANCE_V2', false),
        'conversations' => (bool) env('FEATURE_VENUE_RENTAL_CONVERSATIONS', false),
        // Staged edge API: enable only after legacy delivery and UI are switched safely.
        'private_conversations' => (bool) env('FEATURE_VENUE_RENTAL_PRIVATE_CONVERSATIONS', false),
        'booking_events' => (bool) env('FEATURE_VENUE_RENTAL_BOOKING_EVENTS', false),
        'contributions' => (bool) env('FEATURE_VENUE_RENTAL_CONTRIBUTIONS', false),
        'portal' => (bool) env('FEATURE_VENUE_RENTAL_PORTAL', false),
        'payment_port' => (bool) env('FEATURE_VENUE_RENTAL_PAYMENT_PORT', false),
    ],
    'venue_rental_rollout' => [
        'mode' => env('VENUE_RENTAL_ROLLOUT_MODE', 'all'),
        'percentage' => (int) env('VENUE_RENTAL_ROLLOUT_PERCENTAGE', 100),
        'user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('VENUE_RENTAL_ROLLOUT_USER_IDS', ''))))),
        'venue_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('VENUE_RENTAL_ROLLOUT_VENUE_IDS', ''))))),
        'contract_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('VENUE_RENTAL_ROLLOUT_CONTRACT_IDS', ''))))),
    ],
];
