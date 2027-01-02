<?php

namespace Tests\Unit;

use App\Services\Catalog\PieceCount;
use PHPUnit\Framework\TestCase;

class PieceCountTest extends TestCase
{
    public function test_how_many_pieces_are_sold_together_is_read_however_it_is_written(): void
    {
        foreach (['2', '2 modules', '2 ks', 'Kit of 2', 'kit of two', 'dva', 'два', 'две', 'sada 2 modulů', '2-pack', '2 x 16GB'] as $count) {
            $this->assertSame(2, PieceCount::of('Example 32GB', count: $count), $count);
        }
        foreach (['1', '1 module per item', 'один', 'jeden', null, ''] as $count) {
            $this->assertSame(1, PieceCount::of('Example 32GB', count: $count), (string) $count);
        }
        $this->assertSame(2, PieceCount::of('Example', sizes: ['2 × 24 GB']));
        $this->assertSame(4, PieceCount::of('Example', sizes: ['64 GB', '64 GB (4 modules)']));
        $this->assertSame(2, PieceCount::of('Example', sizes: ['32 GB (kit of 2)']));
        foreach (['Example Fury 32GB (2x16GB) DDR5', 'Example 32 GB Kit (2 × 16 GB)', 'Example 16GB x2 DDR4', 'Комплект пам’яті 2х16 ГБ'] as $title) {
            $this->assertSame(2, PieceCount::of($title), $title);
        }
    }

    public function test_a_number_that_counts_something_else_is_no_kit(): void
    {
        foreach (['1Rx8', '2Rx8 (dual rank, x8 organization)', '1 x 32 GB'] as $layout) {
            $this->assertSame(1, PieceCount::of('Example', sizes: [$layout]), $layout);
        }
        foreach (['Example Radeon RX 9070 XT 16GB', 'Example Laptop 16 X1605, 16 GB RAM', 'Example M.2 2230 NVMe x4 512GB', 'Example 12GB GDDR7'] as $title) {
            $this->assertSame(1, PieceCount::of($title), $title);
        }
    }

    public function test_a_kit_whose_count_nobody_wrote_is_neither_one_piece_nor_two(): void
    {
        $this->assertSame(0, PieceCount::of('Example 48GB DDR5 Memory Kit'));
        $this->assertSame(0, PieceCount::of('Example', count: '1 kit'));
        // What the card counts is believed before a word of its name.
        $this->assertSame(1, PieceCount::of('Example Single 16GB Module (from 32GB kit)', count: '1'));
        $this->assertSame(2, PieceCount::of('Example 48GB Memory Kit', count: '2'));
    }
}
