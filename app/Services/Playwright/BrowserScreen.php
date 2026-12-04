<?php

namespace App\Services\Playwright;

use Closure;

/**
 * Whether the browser can open the way the AI settings ask on this machine. A hidden
 * browser needs nothing; a window needs a screen. Windows and macOS always have one,
 * a Linux server only when something provides it: on the shop's server that is
 * deploy/systemd/ningredy-display.service, a virtual screen at DISPLAY=:99.
 */
final readonly class BrowserScreen
{
    private function __construct(
        public bool $ready,
        public string $explanation,
    ) {}

    /**
     * @param  string  $display  DISPLAY of the process that starts the browser, '' when unset
     * @param  (Closure(string): bool)|null  $exists  how a file is looked for; tests pass their own
     */
    public static function for(bool $headless, string $osFamily, string $display, ?Closure $exists = null): self
    {
        if ($headless) {
            return new self(true, 'the browser runs without a window ("Headless browser" is on in the AI settings)');
        }

        if ($osFamily !== 'Linux') {
            return new self(true, "the window opens on this computer's screen");
        }

        if ($display === '') {
            return new self(false, 'The AI settings ask for a browser window ("Headless browser" is off), and this process has no screen: DISPLAY is empty. '
                ."On the server the bot's services get one from ningredy-display.service (DISPLAY=:99); by hand: DISPLAY=:99 php artisan bot:smoke --machine. "
                .'Or turn "Headless browser" on.');
        }

        // A screen of this machine, ":99" or ":99.0", answers on /tmp/.X11-unix/X99.
        if (preg_match('/^:(\d+)(?:\.\d+)?$/', $display, $match) === 1) {
            $socket = '/tmp/.X11-unix/X'.$match[1];

            if (! ($exists ?? file_exists(...))($socket)) {
                return new self(false, "DISPLAY={$display}, but no screen answers there: {$socket} is missing. "
                    .'Is the virtual screen running? sudo systemctl status ningredy-display');
            }
        }

        return new self(true, 'the window opens on the screen at DISPLAY='.$display);
    }
}
