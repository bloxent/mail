/** A letter: pieces of text, each either words or a value of the panel, in blocks. The same shape as in php/Doc.php. */
export interface Piece { v?: string; k?: string; f?: string; b?: boolean; i?: boolean; a?: string }
export type Text = Piece[];
export type Align = 'start' | 'center';
export type Block =
    | { type: 'heading' | 'text' | 'footer'; text: Text; align?: Align }
    | { type: 'line' }
    | { type: 'facts'; rows: string[] }
    | { type: 'button'; text: Text; to: string; url?: string | null; align?: Align }
    | { type: 'picture'; picture: number; alt: string; wide: number; url?: string | null; align?: Align };
export interface Doc { subject: Text; pre: Text; blocks: Block[] }

/** While it is written every block has a name of its own, so that moving one does not mix up what is typed. */
export type Named = Block & { id: number };
export interface Draft { subject: Text; pre: Text; blocks: Named[] }

let last = 0;
export const named = (block: Block): Named => ({ ...block, id: ++last });
export const opened = (doc: Doc): Draft => ({ subject: doc.subject, pre: doc.pre, blocks: doc.blocks.map(named) });
export const closed = (draft: Draft): Doc => ({ subject: draft.subject, pre: draft.pre, blocks: draft.blocks.map(({ id: _, ...block }) => block as Block) });
export const same = (a: Draft, b: Draft) => JSON.stringify(closed(a)) === JSON.stringify(closed(b));
export const blank = (): Draft => ({ subject: [], pre: [], blocks: [named({ type: 'text', text: [], align: 'start' })] });
export const wordsOf = (text: Text) => text.map((one) => one.v ?? '*').join('').trim();

// A sign without width stands beside each value, so that the cursor finds a place there. It is never kept.
const PLACE = '\u200b';

export interface Shown { text: string; known: boolean; label: string }

function chip(piece: Piece, show: (piece: Piece) => Shown): HTMLElement {
    const one = document.createElement('span');
    one.className = 'mailx-chip';
    one.contentEditable = 'false';
    one.dataset.k = piece.k;
    one.dataset.f = piece.f ?? '';
    one.tabIndex = 0;
    one.role = 'button';
    paint(one, show);
    return one;
}

export function paint(one: HTMLElement, show: (piece: Piece) => Shown): void {
    const { text, known, label } = show({ k: one.dataset.k, f: one.dataset.f });
    if (one.textContent !== text) one.textContent = text;
    one.title = label;
    one.ariaLabel = `${label}: ${text}`;
    one.dataset.known = String(known);
}

/** Draws pieces as something that can be written in. Words only ever become text, never markup. */
export function fill(root: HTMLElement, text: Text, show: (piece: Piece) => Shown): void {
    const nodes: Node[] = [];
    for (const piece of text) {
        let made: Node[] = piece.k ? [document.createTextNode(PLACE), chip(piece, show), document.createTextNode(PLACE)] : (piece.v ?? '').split('\n').flatMap((line, n) => (n ? [document.createElement('br'), document.createTextNode(line)] : [document.createTextNode(line)]));
        for (const [on, tag] of [[piece.i, 'i'], [piece.b, 'b']] as const) {
            if (!on) continue;
            const around = document.createElement(tag);
            around.append(...made);
            made = [around];
        }
        if (piece.a) {
            const link = document.createElement('a');
            link.setAttribute('href', piece.a);
            link.append(...made);
            made = [link];
        }
        nodes.push(...made);
    }
    // A break at the very end is only seen when something follows it.
    if (text.at(-1)?.v?.endsWith('\n')) nodes.push(document.createElement('br'));
    root.replaceChildren(...nodes);
}

/** Reads back what stands there, whatever the browser made of it. */
export function read(root: HTMLElement, single: boolean): Text {
    const out: Text = [];
    const add = (piece: Piece) => {
        const before = out.at(-1);
        if (piece.v !== undefined && before?.v !== undefined && !before.b === !piece.b && !before.i === !piece.i && before.a === piece.a) before.v += piece.v;
        else if (piece.v !== '') out.push(piece);
    };
    const walk = (node: Node, look: Omit<Piece, 'v' | 'k' | 'f'>) => {
        if (node.nodeType === Node.TEXT_NODE) return add({ v: (node.textContent ?? '').replaceAll(PLACE, '').replaceAll('\u00a0', ' '), ...look });
        if (!(node instanceof HTMLElement)) return;
        if (node.dataset.k) return add({ k: node.dataset.k, f: node.dataset.f ?? '', ...look });
        if (node.tagName === 'BR') return add({ v: '\n', ...look });
        // Some browsers put a new line into a box of its own.
        if (/^(DIV|P)$/.test(node.tagName) && out.length) add({ v: '\n', ...look });
        const next = { ...look };
        const weight = node.style.fontWeight;
        if (/^(B|STRONG)$/.test(node.tagName) || weight === 'bold' || Number(weight) >= 600) next.b = true;
        if (/^(I|EM)$/.test(node.tagName) || node.style.fontStyle === 'italic') next.i = true;
        if (node.tagName === 'A' && node.getAttribute('href')) next.a = node.getAttribute('href')!;
        node.childNodes.forEach((one) => walk(one, next));
    };
    root.childNodes.forEach((one) => walk(one, {}));
    const end = out.at(-1);
    // The last break is the browser's own, it holds the empty line open.
    if (end?.v?.endsWith('\n') && root.lastChild && (root.lastChild as HTMLElement).tagName === 'BR') {
        end.v = end.v.slice(0, -1);
        if (!end.v) out.pop();
    }
    return single ? out.map((one) => (one.v === undefined ? one : { ...one, v: one.v.replace(/\n+/g, ' ') })) : out;
}

/** Moves one block to another place. */
export function moved<T>(all: T[], from: number, to: number): T[] {
    const next = [...all];
    const [one] = next.splice(from, 1);
    next.splice(Math.max(0, Math.min(next.length, to)), 0, one!);
    return next;
}

/** What a search found, and behind it what is chosen: the field shows only what is in its list, but the first line is what was looked for. */
export const withChosen = <T extends { value: number }>(found: T[], chosen?: T | null): T[] => (chosen && !found.some((one) => one.value === chosen.value) ? [...found, chosen] : found);
