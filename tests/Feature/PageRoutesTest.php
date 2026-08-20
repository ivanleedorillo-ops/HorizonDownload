<?php

namespace Tests\Feature;

use Database\Seeders\PlatformSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PageRoutesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformSeeder::class);
    }

    public function test_homepage_loads_successfully(): void
    {
        $response = $this->get('/');
        $response->assertStatus(200);
        $response->assertSee('HorizonDownload');
        $response->assertSee('Download Videos.');
    }

    public function test_how_it_works_page_loads(): void
    {
        $response = $this->get('/how-it-works');
        $response->assertStatus(200);
        $response->assertSee('How HorizonDownload Works');
    }

    public function test_supported_platforms_page_loads(): void
    {
        $response = $this->get('/supported-platforms');
        $response->assertStatus(200);
        $response->assertSee('Supported Platforms');
    }

    public function test_privacy_page_loads(): void
    {
        $response = $this->get('/privacy');
        $response->assertStatus(200);
        $response->assertSee('Privacy Policy');
    }

    public function test_terms_page_loads(): void
    {
        $response = $this->get('/terms');
        $response->assertStatus(200);
        $response->assertSee('Terms of Service');
    }

    public function test_contact_page_loads(): void
    {
        $response = $this->get('/contact');
        $response->assertStatus(200);
        $response->assertSee('Contact Support');
    }
}
