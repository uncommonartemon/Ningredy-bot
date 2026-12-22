<?php

namespace Tests\Feature;

use App\Filament\Support\NoticeLines;
use Filament\Notifications\Notification;
use Tests\TestCase;

class NoticeLinesTest extends TestCase
{
    public function test_a_notice_says_each_thing_on_its_line_and_the_data_stays_what_it_is(): void
    {
        $body = NoticeLines::body(['Осталось как было: 1.', null, '', 'Задержка: «< 5 ms» → «Up to <5 ms»']);

        // As Filament draws it: the line break is a tag, and the part after «<» is not taken for one.
        $drawn = Notification::make()->title('Готово')->body($body)->toEmbeddedHtml();
        $this->assertMatchesRegularExpression('~Осталось как было: 1\.<br ?/?>Задержка: «&lt; 5 ms» → «Up to &lt;5 ms»~u', $drawn);
    }

    public function test_a_notice_with_nothing_to_add_has_no_body(): void
    {
        $this->assertNull(NoticeLines::body([]));
        $this->assertNull(NoticeLines::body([null, '']));
    }

    public function test_no_notice_joins_its_lines_with_a_break_the_browser_does_not_show(): void
    {
        $joined = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Filament'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match('/->(?:body|title)\(\s*implode\(\s*"[^"]*\\\\n/', (string) file_get_contents($file->getPathname())) === 1) {
                $joined[] = $file->getFilename();
            }
        }

        $this->assertSame([], $joined);
    }
}
