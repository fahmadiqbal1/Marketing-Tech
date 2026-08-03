<?php

/**
 * Service providers for the Marketing-Tech platform.
 *
 * In Laravel 11 this list is the COMPLETE set of application providers — the
 * framework does NOT additionally auto-load App\Providers\AppServiceProvider.
 * It was missing here, so every binding in AppServiceProvider::register() was
 * silently ignored (classes still auto-resolved by reflection, just never as
 * singletons) and nothing in AppServiceProvider::boot() ever ran — including
 * the Queue::failing hook that is supposed to surface every failed queue job
 * as a critical SystemEvent. Failed jobs were dying silently in failed_jobs.
 *
 * Do not remove AppServiceProvider from this list.
 */
return [
    App\Providers\AppServiceProvider::class,
    App\Providers\HorizonServiceProvider::class,
    App\Providers\SocialCredentialServiceProvider::class,
    App\Providers\IntegrationCredentialServiceProvider::class,
];
