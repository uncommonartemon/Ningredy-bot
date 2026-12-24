// Tells whether an element has gone up off the screen, on every change of that (decision of 2026-12-23). The watched
// area has no lower edge: an element still below the window counts as not gone, so a jump over it in one step (the End
// key, a place in the page the browser returns to) is a change like any other. Returns what stops the watching.
export const watchGoneAbove = (element, tell) => {
    const observer = new IntersectionObserver((entries) => tell(!entries.at(-1).isIntersecting), { rootMargin: '0px 0px 1000000px 0px' });
    observer.observe(element);

    return () => observer.disconnect();
};

// Whether the bar with the price and the cart's button is shown (decision of 2026-12-23). At the foot of a narrow window
// it is the button of the first screen as well: the button itself stands under the photos there, so the bar is shown
// whenever the button is off the screen. On a wide window both are on the first screen, and the bar
// waits until the price has gone up too.
export const barInReach = ({ narrow, priceGone, buttonAway }) => buttonAway && (narrow || priceGone);

// The windows in which the button stands under the photos, or which are too low to hold both: where product.css puts the
// page in one column (1024 px is the first width with two), and any window of a phone lying on its side.
export const NARROW_BAR = '(max-width: 1023px), (max-height: 500px)';
