/* The button that stays in reach on a phone: it comes when the first screen's own button has gone up, and is away while any part of
   the form is in view or once the thank-you stands in its place. It lies over the page, so nothing moves when it comes and goes. */
const bar = document.querySelector('#bar'), first = document.querySelector('.hero .button'), form = document.querySelector('#formular');

if (bar && first && form) {
  const seen = new Map([[first, true], [form, false]]);
  const look = new IntersectionObserver((entries) => {
    entries.forEach((entry) => seen.set(entry.target, entry.isIntersecting || (entry.target === first && entry.boundingClientRect.top > 0)));
    bar.classList.toggle('on', !seen.get(first) && !seen.get(form) && !document.querySelector('form.label')?.hidden);
  });
  look.observe(first); look.observe(form);
}
