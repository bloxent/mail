import { useEffect, useImperativeHandle, useLayoutEffect, useRef, type KeyboardEvent, type Ref } from 'react';
import { fill, paint, read, type Piece, type Shown, type Text } from './doc';

export interface Pen {
    insert: (piece: Piece) => void;
    weight: (what: 'bold' | 'italic') => void;
    /** The words that are marked, or nothing. */
    marked: () => string;
    link: (url: string | null) => void;
    focus: () => void;
    /** The value that was pressed: change the words for "not known", or take it out. */
    change: (chip: HTMLElement, fallback: string | null) => void;
}

/**
 * Text that is written where it stands, with values of the panel in it as small chips. React does not draw inside of it: while somebody
 * types the browser does, and only a change from outside (undo, another language) draws it anew.
 */
export function Rich({ pen, value, onChange, show, single = false, plain = false, label, placeholder, className, onFocus, onChip, onEnter, onEmptyBack }: {
    pen?: Ref<Pen>;
    value: Text;
    onChange: (value: Text) => void;
    show: (piece: Piece) => Shown;
    single?: boolean;
    plain?: boolean;
    label: string;
    placeholder?: string;
    className?: string;
    onFocus?: () => void;
    onChip?: (chip: HTMLElement) => void;
    onEnter?: () => void;
    onEmptyBack?: () => void;
}) {
    const root = useRef<HTMLDivElement>(null);
    const drawn = useRef('');
    const place = useRef<Range | null>(null);
    const showing = useRef(show);
    showing.current = show;

    useLayoutEffect(() => {
        const now = JSON.stringify(value);
        if (now === drawn.current || !root.current) return;
        drawn.current = now;
        place.current = null;
        fill(root.current, value, (piece) => showing.current(piece));
    }, [value]);
    // Another example, another language of the page: only the chips change, the cursor stays.
    useEffect(() => root.current?.querySelectorAll<HTMLElement>('[data-k]').forEach((one) => paint(one, show)), [show]);
    useEffect(() => {
        const keep = () => {
            const now = getSelection();
            if (now?.rangeCount && root.current?.contains(now.getRangeAt(0).commonAncestorContainer)) place.current = now.getRangeAt(0).cloneRange();
        };
        document.addEventListener('selectionchange', keep);
        return () => document.removeEventListener('selectionchange', keep);
    }, []);

    const told = () => {
        if (!root.current) return;
        const next = read(root.current, single);
        // A browser leaves a break behind in an emptied field: then the grey words would not come back.
        if (!next.length) root.current.replaceChildren();
        drawn.current = JSON.stringify(next);
        onChange(next);
    };
    const back = () => {
        const now = getSelection();
        root.current?.focus();
        if (!now || !root.current) return;
        now.removeAllRanges();
        const range = place.current ?? document.createRange();
        if (!place.current) {
            range.selectNodeContents(root.current);
            range.collapse(false);
        }
        now.addRange(range);
    };
    useImperativeHandle(pen, () => ({
        focus: back,
        marked: () => place.current?.toString() ?? '',
        insert: (piece) => {
            back();
            const range = getSelection()?.getRangeAt(0);
            if (!range || !root.current) return;
            range.deleteContents();
            const box = document.createElement('div');
            fill(box, [piece], (one) => showing.current(one));
            const end = box.lastChild!;
            const all = document.createDocumentFragment();
            all.append(...box.childNodes);
            range.insertNode(all);
            range.setStartAfter(end);
            range.collapse(true);
            getSelection()?.removeAllRanges();
            getSelection()?.addRange(range);
            place.current = range.cloneRange();
            told();
        },
        weight: (what) => {
            back();
            document.execCommand('styleWithCSS', false, 'false');
            document.execCommand(what);
            told();
        },
        link: (url) => {
            back();
            if (url && !place.current?.toString()) document.execCommand('insertText', false, url);
            if (url && place.current?.collapsed) {
                const now = getSelection()!;
                for (let n = 0; n < url.length; n++) now.modify('extend', 'backward', 'character');
            }
            document.execCommand(url ? 'createLink' : 'unlink', false, url ?? undefined);
            told();
        },
        change: (chip, fallback) => {
            if (!root.current?.contains(chip)) return;
            if (fallback === null) chip.remove();
            else {
                chip.dataset.f = fallback;
                paint(chip, showing.current);
            }
            told();
        },
    }));

    const press = (event: KeyboardEvent<HTMLDivElement>) => {
        if (event.nativeEvent.isComposing) return;
        const chip = (event.target as HTMLElement).closest<HTMLElement>('[data-k]');
        if (chip && /^(Enter| |Delete|Backspace)$/.test(event.key)) {
            event.preventDefault();
            if (event.key === 'Enter' || event.key === ' ') return onChip?.(chip);
            chip.remove();
            root.current?.focus();
            told();
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (single) onEnter?.();
            else document.execCommand('insertLineBreak');
        } else if (event.key === 'Backspace' && !value.length && onEmptyBack) {
            event.preventDefault();
            onEmptyBack();
        } else if (plain && (event.ctrlKey || event.metaKey) && /^[biu]$/i.test(event.key)) event.preventDefault();
        else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'u') event.preventDefault();
    };
    return (
        <div
            ref={root}
            role='textbox'
            aria-multiline={!single}
            aria-label={label}
            tabIndex={0}
            contentEditable
            suppressContentEditableWarning
            spellCheck
            data-empty={!value.length || undefined}
            data-placeholder={placeholder}
            className={`mailx-rich ${className ?? ''}`}
            onInput={told}
            onFocus={onFocus}
            onKeyDown={press}
            onClick={(event) => {
                const chip = (event.target as HTMLElement).closest<HTMLElement>('[data-k]');
                // A link in the text is there to be written, not to be followed.
                if ((event.target as HTMLElement).closest('a')) event.preventDefault();
                if (chip) onChip?.(chip);
            }}
            onPaste={(event) => {
                event.preventDefault();
                const text = event.clipboardData.getData('text/plain').replace(/\r\n?/g, '\n').slice(0, 5000);
                document.execCommand('insertText', false, single ? text.replace(/\s*\n\s*/g, ' ') : text);
            }}
            onDrop={(event) => event.preventDefault()}
        />
    );
}
