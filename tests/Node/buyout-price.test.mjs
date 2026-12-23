import assert from 'node:assert/strict';
import test from 'node:test';
import { crowns } from '../../resources/buyout/price.js';

// The server has the same cases (BuyoutFormTest): the script must not stop what the server would take.
test('a price is read the way people write it', () => {
    for (const [typed, digits] of [['12 000', '12000'], ['12\u00a0000 Kč', '12000'], ['12.000', '12000'], ['12 000,-', '12000'], ['1.250.000,– Kč', '1250000'], ['900 czk', '900'], ['', '']]) {
        assert.equal(crowns(typed), digits, typed);
    }
    for (const typed of ['12,5', '1.5', '12.00', 'Kč', ',-', '100 EUR', '0.500', '-5']) {
        assert.doesNotMatch(crowns(typed), /^\d*$/, typed);
    }
});
