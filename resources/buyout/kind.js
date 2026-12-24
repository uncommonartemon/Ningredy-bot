/* What follows the kind chosen in the form: the lines of the help with the model, the question about accounts, the list of what to
   do before a thing is sent, and the example in the field of parameters. Until a kind is chosen everything shows, as without scripts. */
const $$ = (s, e = document) => [...e.querySelectorAll(s)];

export const follow = (examples) => {
  const kind = document.querySelector('[name=kind]:checked')?.value ?? '';
  for (const list of $$('[data-follows]')) {
    const lines = $$('[data-for]', list), own = lines.filter((line) => line.dataset.for.split(' ').includes(kind));
    // A list with nothing for this kind stays whole; a single question that is not about it goes.
    const all = !kind || (lines.length > 1 && !own.length);
    lines.forEach((line) => { line.hidden = !all && !own.includes(line); });
    list.classList.toggle('chosen', !all);
  }
  const specs = document.querySelector('#specs');
  if (specs && examples) specs.placeholder = examples[kind] ?? examples.notebook;
};
