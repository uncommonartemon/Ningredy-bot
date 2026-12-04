<?php

namespace Tests\Unit;

use App\Services\Playwright\BrowserScreen;
use PHPUnit\Framework\TestCase;

class BrowserScreenTest extends TestCase
{
    public function test_a_hidden_browser_needs_no_screen(): void
    {
        $this->assertTrue(BrowserScreen::for(true, 'Linux', '', fn (): bool => false)->ready);
    }

    public function test_windows_and_macos_always_have_a_screen_for_the_window(): void
    {
        foreach (['Windows', 'Darwin'] as $os) {
            $this->assertTrue(BrowserScreen::for(false, $os, '', fn (): bool => false)->ready, $os);
        }
    }

    public function test_a_linux_server_without_a_screen_cannot_open_the_window_and_names_where_one_comes_from(): void
    {
        // Decision of 2026-12-04: the window is the AI settings' choice on the server too, and a
        // virtual screen draws it. Before that, a database that asked for a window met a server
        // without a screen: every launch ended in "Missing X server or $DISPLAY" while the machine
        // check reported the browser stack as ready.
        $screen = BrowserScreen::for(false, 'Linux', '', fn (): bool => true);

        $this->assertFalse($screen->ready);
        $this->assertStringContainsString('ningredy-display.service', $screen->explanation);
        $this->assertStringContainsString('Headless browser', $screen->explanation);
    }

    public function test_a_screen_that_is_named_but_does_not_answer_is_reported_with_its_socket(): void
    {
        $looked = [];
        $screen = BrowserScreen::for(false, 'Linux', ':99', function (string $path) use (&$looked): bool {
            $looked[] = $path;

            return false;
        });

        $this->assertFalse($screen->ready);
        $this->assertSame(['/tmp/.X11-unix/X99'], $looked);
        $this->assertStringContainsString('/tmp/.X11-unix/X99', $screen->explanation);
    }

    public function test_the_window_opens_on_a_screen_that_answers(): void
    {
        $screen = BrowserScreen::for(false, 'Linux', ':99.0', fn (string $path): bool => $path === '/tmp/.X11-unix/X99');

        $this->assertTrue($screen->ready);
        $this->assertStringContainsString('DISPLAY=:99.0', $screen->explanation);
    }

    public function test_a_screen_on_another_host_is_taken_as_named(): void
    {
        // A forwarded or remote screen has no socket here to look at.
        $this->assertTrue(BrowserScreen::for(false, 'Linux', 'localhost:10.0', fn (): bool => false)->ready);
    }
}
