{{-- The search boxes of the admin (decision of 2026-12-02). --}}
<style>
    /* A group of results is headed as Russian writes a title: one capital letter, not one per word. */
    .fi-global-search-result-group-header {
        text-transform: none;
    }

    .fi-global-search-result-group-header::first-letter {
        text-transform: uppercase;
    }

    /* A list's box says what it looks at, so it is wide enough to say it. */
    @media (min-width: 64rem) {
        .fi-ta-search-field {
            min-width: 27rem;
        }

        .fi-global-search-field {
            min-width: 18rem;
        }
    }

    /* What a search found a product by, under its name: one line, like the name itself. */
    .products-table-compact .products-title-cell .fi-ta-text-description {
        display: block;
        max-width: 100%;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
</style>
