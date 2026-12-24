/* The buyout page's form: errors under their fields, pictures made smaller before they are sent, the answer in place of the form.
   The server checks everything again and says the same words (App\Services\Buyout\BuyoutForm). */
import { line } from './line.js';
import { crowns } from './price.js';
import { follow } from './kind.js';
import { give } from './link.js';

const $ = (s, e = document) => e.querySelector(s), $$ = (s, e = document) => [...e.querySelectorAll(s)];
const calm = matchMedia('(prefers-reduced-motion: reduce)');
const go = (e) => e.scrollIntoView({ behavior: calm.matches ? 'auto' : 'smooth', block: 'center' });
const panel = (state) => { $$('[data-state]').forEach((e) => { e.hidden = e.dataset.state !== state; }); };

const form = $('form.label');
if (form) start(); else if ($('[data-sent]')) line.sign();

function start() {
  const T = JSON.parse($('#page-data').textContent); // {errors, form}: the texts the script says
  const preview = $('[data-preview]') !== null; // the admin's look at the page: the form is seen and sends nothing
  $$('[data-kind]').forEach((a) => a.addEventListener('click', () => { const r = $(`[name=kind][value=${a.dataset.kind}]`); r.checked = true; clear('kind'); follow(T.form.specs_examples); }));
  $$('[name=kind]', form).forEach((r) => r.addEventListener('change', () => follow(T.form.specs_examples))); follow(T.form.specs_examples);
  addEventListener('pageshow', () => follow(T.form.specs_examples)); // on the way back the browser puts the chosen kind back only after this script has run
  form.noValidate = true;

  const MAX = +$('#photos').dataset.most, BIG = 8 * 1024 * 1024, KINDS = ['image/jpeg', 'image/png', 'image/webp'];
  let photos = []; const shots = $('#shots'), input = $('#photos'), drop = $('#drop'), alertBox = $('#alert');

  /* errors stand under their field */
  const holder = (name) => $(`[data-field="${name}"]`, form);
  const clear = (name) => { const h = holder(name); if (!h) return; h.classList.remove('bad'); const e = $('.err', h); e.hidden = true; e.textContent = ''; $$('input,textarea', h).forEach((i) => i.removeAttribute('aria-invalid')); };
  const mark = (name, text) => { const h = holder(name); if (!h) return; h.classList.add('bad'); const e = $('.err', h); e.textContent = text; e.hidden = false; $$('input,textarea', h).forEach((i) => i.setAttribute('aria-invalid', 'true')); };
  const say = (text) => { alertBox.textContent = text; alertBox.hidden = !text; };
  const show = (errors) => { // errors as the server gives them: {"field": ["message"]}; photos.0 belongs to photos
    $$('[data-field]', form).forEach((e) => clear(e.dataset.field)); let known = false; for (const key in errors) { const name = key.split('.')[0]; if (holder(name) && !holder(name).classList.contains('bad')) { mark(name, [].concat(errors[key])[0]); known = true; } }
    say(known ? T.form.errors_title : [].concat(Object.values(errors)[0] || T.form.failed)[0]);
    const first = $('.bad', form); if (first) { const f = $('input,textarea', first); f.focus({ preventScroll: true }); go(first); } else { alertBox.focus({ preventScroll: true }); go(alertBox); } };
  const check = () => { const v = new FormData(form), e = {}, has = (k) => String(v.get(k) || '').trim();
    if (!v.get('kind')) e.kind = T.errors.kind; if (!has('model')) e.model = T.errors.model; if (has('price') && !/^\d+$/.test(crowns(has('price')))) e.price = T.errors.price; if (!v.get('condition')) e.condition = T.errors.condition; if (!v.get('handover')) e.handover = T.errors.handover;
    if (has('quantity') && !/^0*[1-9]\d*$/.test(has('quantity'))) e.quantity = T.errors.quantity;
    if (!has('name')) e.name = T.errors.name; const reply = v.get('reply');
    if ((reply === 'call' || reply === 'message') && !has('phone')) e.phone = T.errors.reply_phone; else if (reply === 'email' && !has('email')) e.email = T.errors.reply_email; else if (!has('phone') && !has('email')) e.phone = T.errors.contact;
    if (has('email') && !/^\S+@\S+\.\S+$/.test(has('email'))) e.email = T.errors.email; return e; };
  form.addEventListener('input', (ev) => { const h = ev.target.closest('[data-field]'); if (!h || h.dataset.field === 'photos') return; clear(h.dataset.field); if (h.dataset.field === 'email') { const p = $('#e-phone'); if (p.textContent === T.errors.contact) clear('phone'); }
    if (h.dataset.field === 'reply') { if ($('#e-phone').textContent === T.errors.reply_phone) clear('phone'); if ($('#e-email').textContent === T.errors.reply_email) clear('email'); } }); // another way to answer needs another contact

  /* pictures: made smaller here when the browser can, shown on small canvases (no blob: addresses: the page's policy does not allow them) */
  const smaller = async (file) => { if (!window.createImageBitmap) return { file }; let bitmap; try { bitmap = await createImageBitmap(file); } catch { return null; } // null: not a picture the browser can open
    const sized = (side) => { const k = Math.min(1, side / Math.max(bitmap.width, bitmap.height)), c = document.createElement('canvas'); c.width = Math.max(1, Math.round(bitmap.width * k)); c.height = Math.max(1, Math.round(bitmap.height * k)); const x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(bitmap, 0, 0, c.width, c.height); return c; };
    const small = sized(320); let out = file; if (Math.max(bitmap.width, bitmap.height) > 2000 || file.size > 1.5e6) { const blob = await new Promise((r) => sized(2000).toBlob(r, 'image/jpeg', .86)); if (blob && blob.size < file.size) out = new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }); } bitmap.close(); return { file: out, small }; };
  const list = () => { shots.replaceChildren(...photos.map((p, i) => { const li = document.createElement('li'); if (p.small) li.append(p.small); const b = document.createElement('button'); b.type = 'button'; b.setAttribute('aria-label', T.form.photos_remove.replace('{number}', i + 1)); b.addEventListener('click', () => { photos.splice(i, 1); clear('photos'); list(); ($('button', shots) || input).focus(); }); li.append(b); return li; })); drop.classList.toggle('has', photos.length > 0); drop.classList.toggle('full', photos.length >= MAX); };
  const add = async (files) => { clear('photos'); let wrong = ''; drop.classList.add('busy'); for (const f of files) { if (photos.length >= MAX) { wrong = T.errors.photos_many; break; } if (!KINDS.includes(f.type)) { wrong = T.errors.photo_type; continue; } const p = await smaller(f); if (!p) { wrong = T.errors.photo_unreadable; continue; } if (p.file.size > BIG) { wrong = T.errors.photo_big; continue; } if (photos.length < MAX) photos.push(p); list(); } drop.classList.remove('busy'); if (wrong) mark('photos', wrong); };
  let adding = Promise.resolve(); const take = (files) => { adding = adding.then(() => add(files)).catch(() => { drop.classList.remove('busy'); mark('photos', T.errors.photo_unreadable); }); };
  input.addEventListener('change', () => { const files = [...input.files]; input.value = ''; take(files); });
  for (const type of ['dragenter', 'dragover']) drop.addEventListener(type, (e) => { e.preventDefault(); drop.classList.add('over'); });
  for (const type of ['dragleave', 'drop']) drop.addEventListener(type, (e) => { e.preventDefault(); drop.classList.remove('over'); });
  drop.addEventListener('drop', (e) => { const files = [...e.dataTransfer.files]; take(files); });

  /* sending */
  const button = $('#send'), post = (body) => fetch(form.action, { method: 'POST', body, headers: { Accept: 'application/json' } }); let busy = false;
  const working = (on) => { busy = on; button.classList.toggle('busy', on); button.setAttribute('aria-disabled', on); $('span', button).textContent = T.form[on ? 'sending' : 'submit']; };
  form.addEventListener('submit', async (ev) => { ev.preventDefault(); if (busy || preview) return; say(''); const wrong = check(); if (Object.keys(wrong).length) return show(wrong);
    working(true); try { await adding; const body = new FormData(form); body.delete('photos[]'); photos.forEach((p) => body.append('photos[]', p.file, p.file.name)); body.set('price', crowns(body.get('price')));
      const answer = await post(body), json = await answer.json().catch(() => ({}));
      if (answer.status === 201 && json.ok) { $('[data-number]').textContent = json.number; give(json); panel('sent'); const done = $('.label-sent'); done.classList.add('fresh'); done.focus({ preventScroll: true }); go(done); line.sign(); }
      else if (answer.status === 422 && json.errors) show(json.errors);
      else if (answer.status === 413) show({ photos: [T.errors.photos_heavy] });
      else { say(answer.status === 429 ? json.message || T.errors.limited : T.form.failed); alertBox.focus({ preventScroll: true }); go(alertBox); }
    } catch { say(T.form.failed); alertBox.focus({ preventScroll: true }); go(alertBox); } finally { working(false); } });
  $('.again').addEventListener('click', (ev) => { ev.preventDefault(); ['model', 'description', 'price', 'specs'].forEach((k) => { form[k].value = ''; }); form.quantity.value = '1'; $$('[name=kind],[name=condition],[name=age],[name=accounts],[name="extras[]"]', form).forEach((r) => { r.checked = r.name === 'kind' && r.value === form.dataset.opensWith; }); /* the page of a kind opens with it again */ follow(T.form.specs_examples); photos = []; list(); say(''); panel('form'); line.unsign(); go($('.cell-what', form)); $('[name=kind]:checked, [name=kind]:enabled', form).focus({ preventScroll: true }); });

  /* the page came back from a plain post with errors drawn by the server: the first of them is shown */
  const refused = $('.bad', form) || (alertBox.hidden ? null : alertBox); if (refused) go(refused);
}
