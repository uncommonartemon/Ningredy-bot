/* A price as people write it - «12 000», «12.000», «12 000,-», «12 000 Kč» - as bare digits; anything else is left as it is.
   The server reads it by the same rule (App\Services\Buyout\BuyoutForm::crowns()). */
export const crowns = (typed) => {
    const price = String(typed).replace(/\s+/g, '');
    const said = price.match(/^(\d+|[1-9]\d{0,2}(?:\.\d{3})+)(?:,(?:--?|[–—]))?(?:Kč|Kc|CZK)?$/iu);

    return said ? said[1].replaceAll('.', '') : price;
};
