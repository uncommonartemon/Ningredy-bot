import { useI18n } from './i18n';

// One way to write a price on the storefront: whole units in the visitor's locale.
export const usePrice = () => {
    const { localeTag, t } = useI18n();
    const formatPrice = (value, currency) => {
        // Every card and offer has a price (decision of 2026-12-19); a cart's line whose offer has lost its price since
        // it was added is the one thing that still says the price is not stated.
        if (value === null || value === undefined) return t('priceUnavailable');
        try {
            return new Intl.NumberFormat(localeTag.value, { style: 'currency', currency: currency || 'CZK', maximumFractionDigits: 0 }).format(value);
        } catch {
            return `${new Intl.NumberFormat(localeTag.value).format(value)} ${currency || ''}`.trim();
        }
    };
    // A card shows the cheapest of the offers it stands for; when they cost differently, its price is said «from»
    // (decision of 2026-12-14). The server decides it (`price_from`), on the ordinary prices.
    const priceFrom = (product) => (product?.price_from ? t('from') : null);
    const cardPrice = (product) => [priceFrom(product), formatPrice(product?.price, product?.currency)].filter(Boolean).join(' ');

    return { formatPrice, priceFrom, cardPrice };
};
