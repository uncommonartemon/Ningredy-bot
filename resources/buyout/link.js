/* The link a seller follows an offer by, on the thank-you: copied by one press, or handed to another app where the browser can
   share. The address itself stands there as a link in any case, so a refused press only marks it for copying by hand. */
const $ = (s) => document.querySelector(s);
const link = $('[data-link]'), copy = $('[data-copy]'), share = $('[data-share]'), letter = $('[data-letter]');

export const give = (answer) => { link.href = answer.link; link.textContent = answer.link; letter.href = answer.letter; if (copy) copy.textContent = said; };
const said = copy?.textContent;

if (link && copy) {
  copy.hidden = false;
  copy.setAttribute('aria-live', 'polite');
  copy.addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(link.href); copy.textContent = copy.dataset.done; }
    catch { getSelection().selectAllChildren(link); }
  });
  if (navigator.share) {
    share.hidden = false;
    // Closing the list of apps is not a failure.
    share.addEventListener('click', () => navigator.share({ title: share.dataset.title, url: link.href }).catch(() => {}));
  }
}
