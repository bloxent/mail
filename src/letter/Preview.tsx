import { Dialog } from '@pterodactyl/sdk';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { send, type LookValue, type Seen } from '../api';
import { mark } from '../mark';
import { Pending, Picks, Quiet } from '../ui';
import { useWords } from '../words';
import type { Doc } from './doc';

const WAYS = ['computer', 'phone', 'dark', 'turned'] as const;
type Way = (typeof WAYS)[number] | 'plain';

/** What the letter becomes, asked for a moment after the last change. The panel draws it with the same code that sends it. */
export function useSeen(ask: { kind: string; language: string; doc: Doc | null; other?: Doc | null; server?: number | null; look?: LookValue }) {
    const body = JSON.stringify({ kind: ask.kind, language: ask.language, doc: ask.doc, other: ask.other ?? null, server: ask.server ?? null, ...(ask.look ? { look: ask.look } : {}) });
    const [asked, setAsked] = useState(body);
    useEffect(() => {
        const later = setTimeout(() => setAsked(body), 450);
        return () => clearTimeout(later);
    }, [body]);
    return useQuery({ queryKey: ['mail', 'seen', asked], queryFn: () => send<Seen>('post', '/preview', JSON.parse(asked)), enabled: ask.doc !== null, placeholderData: keepPreviousData, retry: false, gcTime: 30_000, staleTime: 60_000 });
}

/** A letter in a frame of its own, in which nothing can run and nothing leads away. */
const Frame = ({ html, title, className }: { html: string; title: string; className: string }) => <iframe sandbox='' srcDoc={html} title={title} className={className} tabIndex={-1} />;

const htmlOf = (seen: Seen, way: Way) => (way === 'dark' ? seen.dark : way === 'turned' ? seen.turned : seen.light);

/** Four pictures of the same letter side by side; one press makes one of them large. */
export function Preview({ seen, error, again, language }: { seen: Seen | undefined; error: unknown; again: () => void; language: string }) {
    const { t, dir } = useWords();
    const [large, setLarge] = useState<Way | null>(null);
    const name = (way: Way) => (way === 'turned' ? t(language === 'ar' ? 'seen.left' : 'seen.right') : t(`seen.${way}`));
    if (!seen) return <Pending error={error} again={again} />;
    return (
        <div className='mailx-seen'>
            {WAYS.map((way) => (
                <button key={way} type='button' className='mailx-thumb' data-way={way} aria-label={t('seen.larger', { name: name(way) })} onClick={() => setLarge(way)}>
                    <span className='mailx-thumb-box'><Frame html={htmlOf(seen, way)} title={name(way)} className='mailx-frame' /></span>
                    <span>{name(way)}</span>
                </button>
            ))}
            <button type='button' className='mailx-small' onClick={() => setLarge('plain')}>{t('seen.plain_see')}</button>
            <Quiet>{t('seen.about')}</Quiet>
            <Dialog open={large !== null} title={t('seen.title')} onClose={() => setLarge(null)}>
                <div ref={mark} className='mailx-ask' data-large dir={dir}>
                    <Picks label={t('seen.title')} value={large ?? 'computer'} options={[...WAYS, 'plain' as const].map((one) => ({ value: one, label: name(one) }))} onChange={setLarge} />
                    <p><span className='mailx-quiet'>{t('editor.subject')}</span> <bdi dir={language === 'ar' ? 'rtl' : 'ltr'}>{seen.subject}</bdi></p>
                    {large === 'plain' ? <pre className='mailx-plain' dir={language === 'ar' ? 'rtl' : 'ltr'}>{seen.plain}</pre> : large && <Frame key={large} html={htmlOf(seen, large)} title={name(large)} className={`mailx-large mailx-large-${large}`} />}
                </div>
            </Dialog>
        </div>
    );
}
