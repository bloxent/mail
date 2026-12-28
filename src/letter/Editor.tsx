import { Button, Input, Select, toast } from '@pterodactyl/sdk';
import { ArrowDown, ArrowUp, Bold, GripVertical, Heading, Image, Italic, Link2, List, Minus, MousePointerClick, PanelBottom, Trash2, Type, Undo2 } from 'lucide-react';
import { useCallback, useEffect, useId, useMemo, useRef, useState, type CSSProperties, type ReactNode } from 'react';
import { pictureUrl, upload, type Colours, type Kind, type Seen, type Setup } from '../api';
import { Ask, Line, Picks, Quiet, Small } from '../ui';
import { useWords } from '../words';
import { moved, named, type Block, type Draft, type Named, type Piece, type Shown } from './doc';
import { Rich, type Pen } from './Rich';

const ADD = [
    ['text', Type],
    ['heading', Heading],
    ['picture', Image],
    ['button', MousePointerClick],
    ['facts', List],
    ['line', Minus],
    ['footer', PanelBottom],
] as const;

const colours = (from: { light: Colours; dark: Colours }): CSSProperties => Object.fromEntries(Object.entries(from.light).map(([name, value]) => [`--letter-${name}`, value])) as CSSProperties;

/** The letter is its own editor: every word is written where it stands. */
export function Editor({ draft, onChange, kind, language, setup, seen, wrong }: {
    draft: Draft;
    onChange: (draft: Draft) => void;
    kind: Kind;
    language: string;
    setup: Setup;
    seen: Seen | undefined;
    wrong?: ReactNode;
}) {
    const { t, dir, problem } = useWords();
    const id = useId();
    // Which part the tools work on: a block by its name, or one of the two lines of the head.
    const [at, setAt] = useState<number | 'subject' | 'pre' | null>(null);
    const [link, setLink] = useState<string | null>(null);
    const [chip, setChip] = useState<HTMLElement | null>(null);
    const [fallback, setFallback] = useState('');
    const [busy, setBusy] = useState(false);
    const [drop, setDrop] = useState<number | null>(null);
    const [dragged, setDragged] = useState<number | null>(null);
    const [said, setSaid] = useState('');
    const [, setPast] = useState(0);
    const pens = useRef(new Map<number | string, Pen>());
    const past = useRef<{ draft: Draft; at: number }[]>([]);
    const now = useRef(draft);
    now.current = draft;
    const canvas = useRef<HTMLDivElement>(null);
    const file = useRef<HTMLInputElement>(null);
    const place = useRef<{ block: number | null; n: number }>({ block: null, n: 0 });

    // Another language or a fresh start brings another letter: what was before belongs to the old one.
    useEffect(() => {
        past.current = [];
        setAt(null);
        setChip(null);
        setPast(0);
    }, [language, kind.id]);

    const values = seen?.values;
    const show = useCallback((piece: Piece): Shown => {
        const known = values?.[piece.k!];
        return { text: known ?? (piece.f || t('editor.unknown')), known: !!known, label: t(`value.${piece.k}`) };
    }, [values, t]);

    /** Every change goes through here. Typing in one part counts as one step for a while. */
    const change = (next: Draft, step = false) => {
        const last = past.current.at(-1);
        if (step || !last || Date.now() - last.at > 1500) past.current = [...past.current.slice(-49), { draft: now.current, at: step ? 0 : Date.now() }];
        now.current = next;
        setPast(past.current.length);
        onChange(next);
    };
    const undo = () => {
        const last = past.current.pop();
        if (!last) return;
        setPast(past.current.length);
        setChip(null);
        now.current = last.draft;
        onChange(last.draft);
    };
    const set = (block: number, more: Partial<Block>, step = false) => change({ ...now.current, blocks: now.current.blocks.map((one) => (one.id === block ? ({ ...one, ...more } as Named) : one)) }, step);
    const focus = (what: number | string) => setTimeout(() => pens.current.get(what)?.focus(), 30);
    const put = (block: Block, n: number) => {
        const made = named(block);
        const blocks = [...now.current.blocks];
        blocks.splice(n, 0, made);
        change({ ...now.current, blocks }, true);
        setAt(made.id);
        focus(made.id);
    };
    const move = (block: number, to: number) => {
        const from = now.current.blocks.findIndex((one) => one.id === block);
        const last = now.current.blocks.length - 1;
        to = Math.max(0, Math.min(last, to));
        if (from < 0 || to === from) return;
        change({ ...now.current, blocks: moved(now.current.blocks, from, to) }, true);
        setSaid(t('editor.moved', { nr: to + 1, all: last + 1 }));
    };
    const remove = (block: number) => {
        const from = now.current.blocks.findIndex((one) => one.id === block);
        const blocks = now.current.blocks.filter((one) => one.id !== block);
        change({ ...now.current, blocks }, true);
        const next = blocks[Math.max(0, from - 1)];
        setAt(next?.id ?? null);
        setSaid(t('editor.removed'));
        if (next) focus(next.id);
    };
    const add = (type: (typeof ADD)[number][0], n?: number) => {
        const here = draft.blocks.findIndex((one) => one.id === at);
        n ??= here < 0 ? draft.blocks.length : here + 1;
        if (type === 'picture') {
            place.current = { block: null, n };
            return file.current?.click();
        }
        const blocks: Record<Exclude<typeof type, 'picture'>, Block> = {
            text: { type: 'text', text: [], align: 'start' },
            heading: { type: 'heading', text: [], align: 'start' },
            button: { type: 'button', text: [], to: kind.links[0] ?? 'url', align: 'start' },
            facts: { type: 'facts', rows: kind.values.includes('server_name') ? ['server_name', 'server_address'].filter((one) => kind.values.includes(one)) : ['person_username'] },
            line: { type: 'line' },
            footer: { type: 'footer', text: [], align: 'start' },
        };
        // The footer always closes the letter.
        put(blocks[type], type === 'footer' ? draft.blocks.length : n);
    };
    const take = async (files: FileList | null) => {
        const one = files?.[0];
        if (!one) return;
        setBusy(true);
        try {
            const made = await upload(one);
            if (place.current.block !== null) set(place.current.block, { picture: made.id } as Partial<Block>, true);
            else put({ type: 'picture', picture: made.id, alt: '', wide: made.width < 536 ? Math.max(10, Math.round((made.width / 536) * 100)) : 100, align: 'start' }, place.current.n);
        } catch (error) {
            toast.error(problem(error));
        }
        setBusy(false);
        if (file.current) file.current.value = '';
    };

    /** With the mouse or a finger: the line shows where the block will stand, and only letting go moves it. */
    const drag = (event: React.PointerEvent<HTMLButtonElement>, block: number, n: number) => {
        if (event.button) return;
        event.preventDefault();
        const grip = event.currentTarget;
        grip.focus();
        grip.setPointerCapture(event.pointerId);
        // Where the blocks are is measured once, at the start.
        const rows = [...(canvas.current?.querySelectorAll<HTMLElement>('[data-block]') ?? [])].map((one) => { const box = one.getBoundingClientRect(); return box.top + box.height / 2 + window.scrollY; });
        let to = n;
        const go = (move: PointerEvent) => {
            const y = move.clientY + window.scrollY;
            to = rows.filter((middle) => middle < y).length;
            setDragged(block);
            setDrop(to === n || to === n + 1 ? null : to);
        };
        const end = (up: PointerEvent) => {
            grip.removeEventListener('pointermove', go);
            grip.removeEventListener('pointerup', end);
            grip.removeEventListener('pointercancel', end);
            setDragged(null);
            setDrop(null);
            if (up.type === 'pointerup') move(block, to > n ? to - 1 : to);
        };
        grip.addEventListener('pointermove', go);
        grip.addEventListener('pointerup', end);
        grip.addEventListener('pointercancel', end);
    };

    const active = draft.blocks.find((one) => one.id === at);
    const index = active ? draft.blocks.indexOf(active) : -1;
    const pen = at === null ? undefined : pens.current.get(at);
    const writes = at === 'subject' || at === 'pre' || (active && 'text' in active);
    const rich = active?.type === 'text' || active?.type === 'footer';
    const hold = (name: number | string) => (one: Pen | null) => { if (one) pens.current.set(name, one); else pens.current.delete(name); };
    const pick = (one: HTMLElement) => { setChip(one); setFallback(one.dataset.f ?? ''); };
    const options = useMemo(() => kind.values.map((one) => ({ value: one, label: t(`value.${one}`) })), [kind, t]);
    const leads = [...kind.links.map((one) => ({ value: one, label: t(`to.${one}`) })), { value: 'url', label: t('to.url') }];
    const letterDir = language === 'ar' ? 'rtl' : 'ltr';
    const tool = (label: string, Icon: typeof Bold, go: () => void, off = false) => (
        <button type='button' className='mailx-tool' aria-label={label} title={label} disabled={off} onMouseDown={(event) => event.preventDefault()} onClick={go}><Icon aria-hidden size={18} /></button>
    );

    return (
        <div className='mailx-editor'>
            <div className='mailx-tools' role='toolbar' aria-label={t('editor.tools')}>
                <div className='mailx-tools-row'>
                    {rich && tool(t('editor.bold'), Bold, () => pen?.weight('bold'))}
                    {rich && tool(t('editor.italic'), Italic, () => pen?.weight('italic'))}
                    {rich && tool(t('editor.link'), Link2, () => setLink(''))}
                    {writes && (
                        <div className='mailx-values'>
                            <Select value={null} options={options} placeholder={t('editor.value')} searchPlaceholder={t('editor.value_find')} emptyMessage={t('none_found')}
                                onChange={(value) => pen?.insert({ k: String(value), f: setup.falls[language]?.[String(value)] ?? '' })} />
                        </div>
                    )}
                    {active && tool(t('editor.up'), ArrowUp, () => move(active.id, index - 1), index <= 0)}
                    {active && tool(t('editor.down'), ArrowDown, () => move(active.id, index + 1), index >= draft.blocks.length - 1)}
                    {active && tool(t('editor.remove'), Trash2, () => remove(active.id))}
                    {!active && !writes && <Quiet>{t('editor.begin')}</Quiet>}
                    <span className='mailx-end'>{tool(t('editor.undo'), Undo2, undo, !past.current.length)}</span>
                </div>
                {active && active.type !== 'line' && active.type !== 'facts' && (
                    <div className='mailx-tools-row'>
                        <Picks label={t('editor.align')} value={active.align ?? 'start'} options={(['start', 'center'] as const).map((one) => ({ value: one, label: t(`align.${one}`) }))} onChange={(align) => set(active.id, { align }, true)} />
                        {active.type === 'button' && (
                            <>
                                <div className='mailx-grow'><Select value={active.to} options={leads} onChange={(to) => set(active.id, { to: String(to) }, true)} /></div>
                                {active.to === 'url' && <Input aria-label={t('editor.address')} className='mailx-grow' dir='ltr' type='url' placeholder='https://' value={active.url ?? ''} onChange={(event) => set(active.id, { url: event.currentTarget.value })} />}
                            </>
                        )}
                    </div>
                )}
                {active?.type === 'picture' && (
                    <div className='mailx-pairs'>
                        <Line id={`${id}-alt`} label={t('editor.alt')} help={t('editor.alt_help')}><Input id={`${id}-alt`} maxLength={200} value={active.alt} onChange={(event) => set(active.id, { alt: event.currentTarget.value })} /></Line>
                        <Line id={`${id}-wide`} label={t('editor.wide')}><input id={`${id}-wide`} type='range' min={10} max={100} step={5} value={active.wide} onChange={(event) => set(active.id, { wide: Number(event.currentTarget.value) })} /></Line>
                        <Line id={`${id}-url`} label={t('editor.picture_link')}><Input id={`${id}-url`} dir='ltr' type='url' placeholder='https://' value={active.url ?? ''} onChange={(event) => set(active.id, { url: event.currentTarget.value })} /></Line>
                        <Small disabled={busy} onClick={() => { place.current = { block: active.id, n: 0 }; file.current?.click(); }}>{t('editor.other_picture')}</Small>
                    </div>
                )}
                {active?.type === 'facts' && (
                    <fieldset className='mailx-ticks'>
                        <legend>{t('editor.facts')}</legend>
                        {options.map((one) => (
                            <label key={one.value}>
                                <input type='checkbox' checked={active.rows.includes(one.value)} onChange={(event) => set(active.id, { rows: event.currentTarget.checked ? [...active.rows, one.value] : active.rows.filter((row) => row !== one.value) }, true)} />
                                {one.label}
                            </label>
                        ))}
                    </fieldset>
                )}
                {chip && writes && (
                    <div className='mailx-tools-row mailx-fall'>
                        <Line id={`${id}-fall`} label={t('editor.fallback', { name: t(`value.${chip.dataset.k}`) })} help={t('editor.fallback_help')}>
                            <Input id={`${id}-fall`} maxLength={120} value={fallback} onChange={(event) => { setFallback(event.currentTarget.value); pen?.change(chip, event.currentTarget.value); }} />
                        </Line>
                        <Small onClick={() => { pen?.change(chip, null); setChip(null); }}>{t('editor.value_out')}</Small>
                        <Small onClick={() => { setChip(null); pen?.focus(); }}>{t('editor.ready')}</Small>
                    </div>
                )}
            </div>
            {wrong}

            <div ref={canvas} className='mailx-letter' style={colours(setup.colours)} dir={letterDir} lang={language}
                onKeyDown={(event) => { if ((event.ctrlKey || event.metaKey) && !event.shiftKey && event.key.toLowerCase() === 'z' && past.current.length) { event.preventDefault(); undo(); } }}>
                <div className='mailx-head' dir={dir ?? 'ltr'}>
                    <div><span>{t('editor.from')}</span><bdi>{setup.from.name}</bdi> <bdi className='mailx-quiet'>{setup.from.address}</bdi></div>
                    <div>
                        <span>{t('editor.subject')}</span>
                        <div dir={letterDir}><Rich pen={hold('subject')} single plain value={draft.subject} show={show} label={t('editor.subject')} placeholder={t('editor.subject_place')} className='mailx-subject'
                            onFocus={() => { setAt('subject'); setChip(null); }} onChip={pick} onEnter={() => pens.current.get('pre')?.focus()} onChange={(subject) => change({ ...now.current, subject })} /></div>
                    </div>
                    <div>
                        <span>{t('editor.pre')}</span>
                        <div dir={letterDir}><Rich pen={hold('pre')} single plain value={draft.pre} show={show} label={t('editor.pre')} placeholder={t('editor.pre_place')}
                            onFocus={() => { setAt('pre'); setChip(null); }} onChip={pick} onEnter={() => draft.blocks[0] && pens.current.get(draft.blocks[0].id)?.focus()} onChange={(pre) => change({ ...now.current, pre })} /></div>
                    </div>
                </div>
                <div className='mailx-page-ground'>
                    <div className='mailx-sheet'>
                        <div className='mailx-brand' data-align={setup.head.align}>
                            {setup.head.logo !== null && <img src={pictureUrl(setup.head.logo)} alt='' style={{ width: setup.head.wide }} />}
                            {(setup.head.name || setup.head.logo === null) && <strong><bdi>{values?.panel_name ?? setup.from.name}</bdi></strong>}
                        </div>
                        {draft.blocks.map((block, n) => (
                            <div key={block.id} data-block className='mailx-block' data-type={block.type} data-align={('align' in block && block.align) || 'start'} data-active={block.id === at || undefined} data-dragged={block.id === dragged || undefined}
                                data-drop={drop === n || undefined} onFocusCapture={() => { if (at !== block.id) { setAt(block.id); setChip(null); } }} onClick={() => at !== block.id && setAt(block.id)}>
                                <button type='button' className='mailx-grip' aria-label={t('editor.grip', { nr: n + 1, all: draft.blocks.length, what: t(`block.${block.type}`) })} title={t('editor.grip_help')} onPointerDown={(event) => drag(event, block.id, n)}
                                    onKeyDown={(event) => {
                                        const step = event.key === 'ArrowUp' ? -1 : event.key === 'ArrowDown' ? 1 : 0;
                                        if (step) { event.preventDefault(); move(block.id, n + step); }
                                        if (event.key === 'Delete') { event.preventDefault(); remove(block.id); }
                                    }}><GripVertical aria-hidden size={16} /></button>
                                <Content block={block} pen={hold(block.id)} show={show} seen={seen} footer={t('editor.no_footer')} onChip={pick} set={(more) => set(block.id, more)}
                                    onEnter={() => put({ type: 'text', text: [], align: 'start' }, n + 1)} onEmptyBack={() => remove(block.id)} />
                            </div>
                        ))}
                        {drop === draft.blocks.length && <div className='mailx-drop-end' />}
                        {!draft.blocks.length && <p className='mailx-nothing'>{t('editor.empty')}</p>}
                    </div>
                    {!draft.blocks.some((one) => one.type === 'footer') && <p className='mailx-foot' data-align={setup.head.align}>{setup.footers[language]}</p>}
                </div>
            </div>
            <div className='mailx-add' role='group' aria-label={t('editor.add')}>
                <span className='mailx-quiet'>{t('editor.add')}</span>
                {ADD.filter(([type]) => type !== 'footer' || !draft.blocks.some((one) => one.type === 'footer')).map(([type, Icon]) => (
                    <button key={type} type='button' className='mailx-small' disabled={busy || draft.blocks.length >= 40} onClick={() => add(type)}><Icon aria-hidden size={16} />{t(`block.${type}`)}</button>
                ))}
            </div>
            <input ref={file} type='file' accept='image/png,image/jpeg,image/gif,image/webp' hidden onChange={(event) => void take(event.currentTarget.files)} />
            <p role='status' className='mailx-hear'>{said}</p>
            <Ask open={link !== null} title={t('editor.link')} go={t('editor.link_set')} onClose={() => setLink(null)} disabled={!link || !/^(https?:\/\/|mailto:)\S+$/i.test(link)}
                onGo={() => { const url = link!; setLink(null); setTimeout(() => pen?.link(url), 60); }}>
                <Line id={`${id}-link`} label={t('editor.address')} help={t('editor.link_help')}><Input id={`${id}-link`} dir='ltr' type='url' placeholder='https://' value={link ?? ''} onChange={(event) => setLink(event.currentTarget.value)} /></Line>
                <Button isSecondary color='grey' className='mailx-text' onClick={() => { setLink(null); setTimeout(() => pen?.link(null), 60); }}>{t('editor.link_out')}</Button>
            </Ask>
        </div>
    );
}

/** One block, looking as it will in the letter. */
function Content({ block, pen, show, seen, footer, set, onChip, onEnter, onEmptyBack }: {
    block: Named;
    pen: (pen: Pen | null) => void;
    show: (piece: Piece) => Shown;
    seen: Seen | undefined;
    footer: string;
    set: (more: Partial<Block>) => void;
    onChip: (chip: HTMLElement) => void;
    onEnter: () => void;
    onEmptyBack: () => void;
}) {
    const { t } = useWords();
    const text = { pen, show, onChip, onEmptyBack };
    switch (block.type) {
        case 'heading':
            return <Rich {...text} single value={block.text} label={t('block.heading')} placeholder={t('block.heading')} className='mailx-as-heading' onEnter={onEnter} onChange={(value) => set({ text: value })} />;
        case 'text':
            return <Rich {...text} value={block.text} label={t('block.text')} placeholder={t('editor.write')} onChange={(value) => set({ text: value })} />;
        case 'footer':
            return <Rich {...text} value={block.text} label={t('block.footer')} placeholder={footer} className='mailx-as-footer' onChange={(value) => set({ text: value })} />;
        case 'button':
            return <Rich {...text} single plain value={block.text} label={t('editor.button_words')} placeholder={t('editor.button_words')} className='mailx-as-button' onEnter={onEnter} onChange={(value) => set({ text: value })} />;
        case 'line':
            return <hr />;
        case 'picture':
            return <img src={pictureUrl(block.picture)} alt={block.alt} style={{ width: `${block.wide}%` }} />;
        case 'facts':
            return (
                <dl className='mailx-facts'>
                    {block.rows.map((one) => (
                        <div key={one}><dt>{t(`value.${one}`)}</dt><dd data-known={!!seen?.values[one]}><bdi>{seen?.values[one] ?? t('editor.not_shown')}</bdi></dd></div>
                    ))}
                </dl>
            );
    }
}
