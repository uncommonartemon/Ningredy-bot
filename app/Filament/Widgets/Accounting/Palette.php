<?php

namespace App\Filament\Widgets\Accounting;

/**
 * The colours of the books' charts. A colour belongs to what is counted, so «sold» is the same
 * colour on every chart of the page. The three were checked together for both the light and the
 * dark scheme: apart for colour-blind readers and visible against either background.
 */
final class Palette
{
    public const string BOUGHT = '#338ced';

    public const string SOLD = '#e76624';

    public const string PROFIT = '#00a888';

    /**
     * One series of a chart in its colour.
     *
     * @param  list<float|int>  $data
     * @return array<string, mixed>
     */
    public static function series(string $label, array $data, string $colour): array
    {
        return ['label' => $label, 'data' => $data, 'backgroundColor' => $colour, 'borderColor' => $colour,
            'borderWidth' => 2, 'borderRadius' => 4, 'pointRadius' => 2, 'pointHoverRadius' => 5];
    }
}
