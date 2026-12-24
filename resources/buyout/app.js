/* The buyout page (decision of 2026-12-23): its look, the line drawn as it is scrolled, and its form. Nothing here comes from
   the shop. With scripts off the page shows still pictures and the form posts the plain way. */
import './page.css';
import './form.js';
import './link.js';
import './bar.js';

// From the first press on a jump inside the page glides; until then the page stands where the browser puts it after a reload.
for (const press of ['pointerdown', 'keydown']) addEventListener(press, () => document.documentElement.classList.add('moves'), { once: true, capture: true });
