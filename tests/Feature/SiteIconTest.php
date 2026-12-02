<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteIconTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_storefront_page_names_the_icon_for_the_tab_and_for_a_phone(): void
    {
        $this->withoutVite();

        $this->get('/')
            ->assertOk()
            ->assertSee('<link rel="icon" href="/favicon.svg" type="image/svg+xml">', false)
            ->assertSee('<link rel="icon" href="/favicon.ico" sizes="32x32">', false)
            ->assertSee('<link rel="apple-touch-icon" href="/apple-touch-icon.png">', false);
    }

    public function test_the_admin_sign_in_page_carries_the_same_icon(): void
    {
        $this->get('/admin/login')->assertOk()->assertSee('href="/favicon.svg"', false);
    }

    public function test_every_icon_file_is_a_real_picture(): void
    {
        // A browser asks for /favicon.ico by itself; an empty file there leaves the tab blank.
        $ico = file_get_contents(public_path('favicon.ico'));
        $this->assertSame("\0\0\1\0", substr($ico, 0, 4));
        $this->assertSame(3, unpack('v', substr($ico, 4, 2))[1]);

        $touch = getimagesize(public_path('apple-touch-icon.png'));
        $this->assertSame([180, 180, 'image/png'], [$touch[0], $touch[1], $touch['mime']]);

        $drawing = file_get_contents(public_path('favicon.svg'));
        $this->assertStringStartsWith('<svg ', $drawing);
        // The mark is the letter in the storefront's accent on its ground.
        $this->assertStringContainsString('#52f6da', $drawing);
        $this->assertStringContainsString('#080a10', $drawing);
    }
}
