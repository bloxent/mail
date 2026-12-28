import { Card, Input, Select, toast, useDebouncedCallback } from '@pterodactyl/sdk';
import { useState } from 'react';
import { send, useChange, useRead, type SentRow, type Setup } from '../api';
import { Wrong } from '../letter/Desk';
import { Ask, Line, Name, Pending, Picks, Quiet, Row, Small } from '../ui';
import { ago, exactly, useWords } from '../words';

const TONES: Record<string, 'good' | 'bad' | 'warn' | 'off'> = { sent: 'good', failed: 'bad', unsure: 'warn', begun: 'off', queued: 'off' };

export function Sent({ setup }: { setup: Setup }) {
    const { t, locale } = useWords();
    const [q, setQ] = useState('');
    const [typed, setTyped] = useState('');
    const [state, setState] = useState<'' | 'failed'>('');
    const [kind, setKind] = useState('');
    // The way down: what each page begins under.
    const [before, setBefore] = useState<number[]>([]);
    const [asked, setAsked] = useState<SentRow | null>(null);
    const find = useDebouncedCallback((text: string) => { setBefore([]); setQ(text); }, 300);
    const query = useRead<{ more: boolean; days: number; failed: number; sent: SentRow[] }>(['sent', q, state, kind, before.at(-1) ?? 0], '/sent', { params: { q, state, kind, before: before.at(-1) }, every: before.length ? false : 10_000, keep: true });
    const again = useChange<unknown, number>((id) => send('post', `/sent/${id}/again`), () => { setAsked(null); toast.success(t('sent.again_done')); });
    const kinds = [...setup.kinds.map((one) => one.id), 'many', 'other'];
    const name = (one: Pick<SentRow, 'kind' | 'source'>) => (one.source ? t('sent.of', { name: one.source }) : t(`kind.${one.kind}.name`));
    return (
        <Card title={t('sent.title')}>
            <Quiet>{t('sent.about', { count: query.data?.days ?? 30 })}</Quiet>
            <div className='mailx-filters'>
                <Line id='mailx-sent-q' label={t('find')}><Input id='mailx-sent-q' value={typed} placeholder={t('sent.find')} onChange={(event) => { setTyped(event.currentTarget.value); find(event.currentTarget.value); }} /></Line>
                <Line id='mailx-sent-kind' label={t('sent.which')}><Select id='mailx-sent-kind' value={kind} options={[{ value: '', label: t('sent.every') }, ...kinds.map((one) => ({ value: one, label: t(`kind.${one}.name`) }))]} onChange={(value) => { setBefore([]); setKind(String(value)); }} /></Line>
                <Picks label={t('sent.state')} value={state} options={[{ value: '', label: t('sent.all') }, { value: 'failed', label: t('sent.failed') }]} onChange={(value) => { setBefore([]); setState(value as '' | 'failed'); }} />
            </div>
            {!!query.data?.failed && <p className='mailx-wrong'>{t('sent.failed_day', { count: query.data.failed })}</p>}
            {!query.data ? <Pending error={query.error} again={() => void query.refetch()} /> : query.data.sent.length === 0 ? <Quiet>{t(q || state || kind ? 'none_found' : 'sent.none')}</Quiet> : (
                <ul className='mailx-rows'>
                    {query.data.sent.map((one) => (
                        <Row key={one.id} tone={TONES[one.state] ?? 'off'} title={<>{name(one)}{one.about && <span className='mailx-tag'><Name>{one.about}</Name></span>}</>}
                            about={<>{one.name ? <><Name>{one.name}</Name> </> : null}<bdi>{one.address}</bdi>{one.reason && <span className='mailx-why'>{t(`reason.${one.reason}`)}{one.detail && <> <bdi className='mailx-detail'>{one.detail}</bdi></>}</span>}</>}>
                            <span className='mailx-tag' title={exactly(one.at * 1000, locale)}>{t(`sent_state.${one.state}`)} {ago(one.at * 1000, locale)}</span>
                            {one.again && <Small aria-label={t('sent.again_name', { letter: name(one), name: one.name ?? one.address })} onClick={() => { again.reset(); setAsked(one); }}>{t('sent.again')}</Small>}
                        </Row>
                    ))}
                </ul>
            )}
            {(before.length > 0 || query.data?.more) && (
                <div className='mailx-bar'>
                    <Small disabled={!before.length} onClick={() => setBefore(before.slice(0, -1))}>{t('page_before')}</Small>
                    <Small disabled={!query.data?.more} onClick={() => setBefore([...before, query.data!.sent.at(-1)!.id])}>{t('page_after')}</Small>
                </div>
            )}
            <Wrong error={query.data ? query.error : null} />
            <Quiet>{t('sent.honest')}</Quiet>
            <Ask open={asked !== null} title={t('sent.again_title')} go={t('sent.again')} pending={again.isPending} error={again.error} onClose={() => setAsked(null)} onGo={() => again.mutate(asked!.id)}>
                {asked && <p>{t('sent.again_text', { letter: name(asked), address: asked.address })}</p>}
                {asked && ['password', 'account'].includes(asked.kind) && <Quiet>{t('sent.again_link')}</Quiet>}
            </Ask>
        </Card>
    );
}
