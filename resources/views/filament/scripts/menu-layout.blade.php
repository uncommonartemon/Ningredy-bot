{{-- The menu shows the daily lines and the group of the page that is open; the other groups are
     folded on every page (decision of 2026-12-02). The sidebar reads the folded groups from the
     browser's memory in the script that follows this one, so they are written there first: a
     browser that remembers an older menu, or a group opened to look into it, cannot make the
     menu long again. --}}
@php
    $folded = collect(filament()->getNavigation())
        ->filter(fn (\Filament\Navigation\NavigationGroup $group): bool => filled($group->getLabel()) && $group->isCollapsed() && ! $group->isActive())
        ->map(fn (\Filament\Navigation\NavigationGroup $group): string => $group->getLabel())
        ->values()
        ->all();
    $nonce = \Illuminate\Support\Facades\Vite::cspNonce();
@endphp

<script @if (filled($nonce)) nonce="{{ $nonce }}" @endif>
    localStorage.setItem('collapsedGroups', JSON.stringify(@js($folded)))
</script>
