<?php

return [
    'enabled' => env('IMS_SSO_ENABLED', false),
    'label' => 'Faculty Profiles',
    'home' => '/',
    'scope' => 'identity profile.read profile.edit',
    'issuer' => rtrim(env('IMS_SSO_ISSUER', ''), '/'),
    'id' => env('IMS_SSO_CLIENT_ID'),
    'secret' => env('IMS_SSO_CLIENT_SECRET'),
    'callback' => env('IMS_SSO_REDIRECT_URI'),
];
