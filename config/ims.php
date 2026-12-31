<?php

return [
    'dashboard_client' => env('IMS_SSO_DASHBOARD_ID'),
    'sso_issuer' => env('IMS_SSO_ISSUER'),
    'auth_check_url' => env('IMS_AUTH_CHECK_URL', 'https://ims.nstu.edu.bd/auth/check'),

    'api_base_url' => env('IMS_API_BASE_URL', env('APP_ENV') === 'local' ? 'http://ims.nstu.local/api' : 'https://ims.nstu.edu.bd/api'),
    'university_id' => (int) env('UNIVERSITY_ENTITY_ID', 1),
    'ams_public_url' => env('AMS_PUBLIC_API_URL', env('APP_ENV') === 'local' ? 'http://ams.nstu.local/api/public' : null),
    'ams_internal_url' => env('AMS_INTERNAL_API_URL', env('APP_ENV') === 'local' ? 'http://ams.nstu.local/api/internal' : null),
    'ams_calendar_token' => env('AMS_WEB_CALENDAR_TOKEN'),

    // X-API-KEY of the unified "WebAPIClient" registered in IMS AdminX. Used
    // server-side only (never exposed to the browser) to read guarded IMS
    // endpoints (e.g. additional-contacts, office-addresses).
    'api_key' => env('IMS_API_KEY', ''),

    // Public dashboard profile URL. Owners are linked here (edit mode) to manage
    // contact/office info, which IMS owns as the source of truth.
    'dashboard_profile_url' => env('DASHBOARD_PROFILE_URL', 'http://dashboard.nstu.local/profile'),

    'cache_update_threshold' => 10, // in minutes, default to 60 minutes if not set
    'teacher_directory_cache_update_threshold' => 15,
    'personnel_cache_update_threshold' => 15,

    // How long (minutes) to cache IMS contacts/office lookups.
    'contact_cache_threshold' => (int) env('IMS_CONTACT_CACHE_MINUTES', 5),

];
