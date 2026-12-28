// The letter as the page keeps it, without a browser. What needs one (writing, chips, undo) is tried in a real one.
import { blank, closed, moved, opened, same, withChosen, wordsOf } from '../src/letter/doc.ts';

let asked = 0, wrong = 0;
const is = (what, want, got) => {
    asked++;
    if (JSON.stringify(want) !== JSON.stringify(got)) { wrong++; console.log(`WRONG ${what}: wanted ${JSON.stringify(want)}, got ${JSON.stringify(got)}`); }
};
is('down', ['b', 'c', 'a'], moved(['a', 'b', 'c'], 0, 2));
is('up', ['c', 'a', 'b'], moved(['a', 'b', 'c'], 2, 0));
is('past the end', ['b', 'a'], moved(['a', 'b'], 0, 9));
is('before the start', ['b', 'a'], moved(['a', 'b'], 1, -4));
const doc = { subject: [{ v: 'Hi ' }, { k: 'person_name', f: '' }], pre: [], blocks: [{ type: 'line' }, { type: 'text', text: [{ v: 'x' }], align: 'start' }] };
is('there and back', doc, closed(opened(doc)));
is('names of its own for each part', 2, new Set(opened(doc).blocks.map((one) => one.id)).size);
is('the same letter', true, same(opened(doc), opened(doc)));
is('another letter', false, same(opened(doc), blank()));
is('the words of a subject', 'Hi *', wordsOf(doc.subject));
is('nothing but blanks', '', wordsOf([{ v: '  ' }]));
is('what was looked for stands first', [7, 1], withChosen([{ value: 7 }], { value: 1 }).map((one) => one.value));
is('the chosen one only once', [7, 1], withChosen([{ value: 7 }, { value: 1 }], { value: 1 }).map((one) => one.value));
console.log(`${asked} asked, ${wrong} wrong`);
process.exitCode = wrong ? 1 : 0;
