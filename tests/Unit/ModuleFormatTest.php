<?php

namespace Tests\Unit;

use App\Services\Catalog\ModuleFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which computer a memory module goes into is read from the format its card names (decision of 2026-12-28). */
class ModuleFormatTest extends TestCase
{
    /** @return array<string, array{string, ?string}> */
    public static function writtenFormats(): array
    {
        return [
            'a laptop\'s module' => ['SO-DIMM', ModuleFormat::LAPTOP],
            'in one word, with its contacts' => ['260-pin SODIMM', ModuleFormat::LAPTOP],
            'unbuffered, and still a laptop\'s' => ['Unbuffered SO-DIMM', ModuleFormat::LAPTOP],
            'the newer laptop format' => ['LPCAMM2', ModuleFormat::LAPTOP],
            'a desktop\'s module' => ['UDIMM', ModuleFormat::DESKTOP],
            'a desktop\'s module with a clock' => ['288-pin CUDIMM', ModuleFormat::DESKTOP],
            'a desktop\'s module in words' => ['unbuffered DIMM', ModuleFormat::DESKTOP],
            'a server\'s module' => ['RDIMM', ModuleFormat::SERVER],
            'a server\'s module of the load-reduced kind' => ['LRDIMM', ModuleFormat::SERVER],
            'a server\'s module in words' => ['Registered DIMM', ModuleFormat::SERVER],
            'a module of either' => ['DIMM', null],
            'an unknown word' => ['MiniDIMM', null],
            'nothing' => ['', null],
        ];
    }

    #[DataProvider('writtenFormats')]
    public function test_a_format_names_the_computer(string $written, ?string $place): void
    {
        $this->assertSame($place, ModuleFormat::place($written));
        // The filter keeps its cells in small letters.
        $this->assertSame($place, ModuleFormat::place(mb_strtolower($written)));
    }
}
