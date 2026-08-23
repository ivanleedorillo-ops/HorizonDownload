<?php

namespace Tests;

use App\Services\Security\SafeRedirectResolver;
use App\Services\Security\UrlValidator;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\TestableSafeRedirectResolver;
use Tests\Support\TestableUrlValidator;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Bind test doubles globally across all test cases to eliminate live network dependencies
        $this->app->singleton(UrlValidator::class, TestableUrlValidator::class);
        $this->app->singleton(SafeRedirectResolver::class, function ($app) {
            return new TestableSafeRedirectResolver($app->make(UrlValidator::class));
        });
    }
}
