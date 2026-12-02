<?php

namespace App\Filament\Clusters;

use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;

/**
 * One line of the menu that stands for several pages (decision of 2026-12-02).
 *
 * The menu had twenty-nine lines; folding them into groups left them all there, one press
 * further. A section is one line: it opens its first page, and its pages stand as tabs above
 * the page, so the menu itself has no groups and nothing to unfold. A page joins a section by
 * naming it in $cluster; its place among the tabs is its $navigationSort. A tab is a name: a
 * page of a section has no picture of its own, the picture stands on the section's line.
 */
abstract class Section extends Cluster
{
    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    public static function getNavigationLabel(): string
    {
        return __(parent::getNavigationLabel());
    }

    public static function getClusterBreadcrumb(): ?string
    {
        return static::getNavigationLabel();
    }

    /**
     * A page keeps the address it had before it joined a section: the links the bot sends to
     * the chat and the ones a browser remembers go on working.
     */
    public static function prependClusterSlug(Panel $panel, string $slug): string
    {
        return $slug;
    }

    /** The line of the menu leads straight to the section's first page, without a stop on the way. */
    public static function getNavigationUrl(): string
    {
        $first = static::pages()->first();

        return $first === null ? static::getUrl() : $first::getUrl();
    }

    /**
     * A number with which a page of the section asks for attention is seen from the menu too:
     * the line carries the number of the first such page, with its colour and its hint.
     */
    public static function getNavigationBadge(): ?string
    {
        $page = static::pageWithBadge();

        return $page === null ? null : $page::getNavigationBadge();
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        $page = static::pageWithBadge();

        return $page === null ? null : $page::getNavigationBadgeColor();
    }

    public static function getNavigationBadgeTooltip(): string|Htmlable|null
    {
        $page = static::pageWithBadge();

        return $page === null ? null : $page::getNavigationBadgeTooltip();
    }

    /**
     * The pages of the section a person may open, in the order of its tabs.
     *
     * @return Collection<int, class-string>
     */
    public static function pages(): Collection
    {
        return collect(static::getClusteredComponents())
            ->filter(fn (string $page): bool => $page::shouldRegisterNavigation() && $page::canAccess())
            ->sortBy(fn (string $page): int => $page::getNavigationSort() ?? 0)
            ->values();
    }

    private static function pageWithBadge(): ?string
    {
        return static::pages()->first(fn (string $page): bool => $page::getNavigationBadge() !== null);
    }
}
