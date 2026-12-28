import { Button, Card, Input, Select, Switch, toast, useNavigationBlocker } from '@pterodactyl/sdk';
import { useEffect, useRef, useState } from 'react';
import { sure } from '../address';
import { pictureUrl, send, stopOf, upload, useChange, useRead, type LookAnswer, type LookValue, type Setup } from '../api';
import { SaveBar, Tongues, Wrong } from '../letter/Desk';
import { wordsOf, type Doc } from '../letter/doc';
import { Preview, useSeen } from '../letter/Preview';
import { Rich, type Pen } from '../letter/Rich';
import { Line, Pending, Picks, Quiet, Small } from '../ui';
import { useWords } from '../words';

const value = ({ colour, logo, logo_wide, name, align, footer, all }: LookValue): LookValue => ({ colour, logo, logo_wide, name, align, footer, all });

export function Look({ setup }: { setup: Setup }) {
    const query = useRead<LookAnswer>(['look'], '/look');
    return query.data ? <Form key='look' answer={query.data} setup={setup} again={() => query.refetch()} /> : <Pending error={query.error} again={() => void query.refetch()} />;
}

function Form({ answer, setup, again }: { answer: LookAnswer; setup: Setup; again: () => Promise<{ data?: LookAnswer }> }) {
    const { t, problem } = useWords();
    const [base, setBase] = useState({ look: value(answer.look), version: answer.look.version });
    const [look, setLook] = useState(base.look);
    const [language, setLanguage] = useState(setup.me.language);
    const [busy, setBusy] = useState(false);
    const [writers, setWriters] = useState(answer.writers.map((one) => one.id));
    const file = useRef<HTMLInputElement>(null);
    const pen = useRef<Pen>(null);
    const dirty = JSON.stringify(look) !== JSON.stringify(base.look);
    useNavigationBlocker(() => dirty, { confirm: sure(t('save.leave')) });
    const set = (more: Partial<LookValue>) => setLook((was) => ({ ...was, ...more }));
    // A letter as it is most often sent stands beside the choices.
    const start = useRead<{ doc: Doc }>(['start', 'installed', language], `/letters/installed/${language}/start`, { keep: true });
    const doc = start.data ? { ...start.data.doc, blocks: start.data.doc.blocks.filter((one) => one.type !== 'footer') } : null;
    const seen = useSeen({ kind: 'installed', language, doc, look });
    const save = useChange<LookAnswer>(() => send('put', '/look', { look, version: base.version }), (kept) => { const now = { look: value(kept.look), version: kept.look.version }; setBase(now); setLook(now.look); toast.success(t('save.done')); });
    const keep = useChange<LookAnswer, number[]>((ids) => send('put', '/writers', { ids }), (kept) => { setWriters(kept.writers.map((one) => one.id)); toast.success(t('save.done')); });
    useEffect(() => { if (keep.error) setWriters(answer.writers.map((one) => one.id)); }, [keep.error]);
    const take = async (files: FileList | null) => {
        if (!files?.[0]) return;
        setBusy(true);
        try {
            const made = await upload(files[0]);
            set({ logo: made.id, logo_wide: Math.max(24, Math.min(160, made.width)) });
        } catch (error) {
            toast.error(problem(error));
        }
        setBusy(false);
        if (file.current) file.current.value = '';
    };
    const colour = look.colour ?? answer.colours.light.main;
    return (
        <div className='mailx-stack mailx-part'>
            <div className='mailx-desk'>
                <div className='mailx-stack'>
                    <Card title={t('look.title')}>
                        <Quiet>{t('look.about')}</Quiet>
                        <div className='mailx-line'>
                            <span className='mailx-label'>{t('look.colour')}</span>
                            <Picks label={t('look.colour')} value={look.colour === null ? 0 : 1} options={[{ value: 0, label: t(answer.roost ? 'look.roost' : 'look.usual') }, { value: 1, label: t('look.own') }]} onChange={(own) => set({ colour: own ? colour : null })} />
                            {look.colour !== null && <div className='mailx-bar'><input type='color' className='mailx-colour' aria-label={t('look.colour')} value={look.colour} onChange={(event) => set({ colour: event.currentTarget.value })} /><Input aria-label={t('look.code')} dir='ltr' maxLength={7} value={look.colour} onChange={(event) => set({ colour: event.currentTarget.value })} /></div>}
                            <Quiet>{t('look.readable')}</Quiet>
                        </div>
                        <div className='mailx-line'>
                            <span className='mailx-label'>{t('look.logo')}</span>
                            <div className='mailx-bar'>
                                {look.logo !== null && <img className='mailx-logo' src={pictureUrl(look.logo)} alt={t('look.logo')} />}
                                <Small disabled={busy} onClick={() => file.current?.click()}>{t(look.logo === null ? 'look.logo_take' : 'look.logo_other')}</Small>
                                {look.logo !== null && <Small onClick={() => set({ logo: null, name: true })}>{t('look.logo_out')}</Small>}
                            </div>
                            <Quiet>{t('look.logo_help')}</Quiet>
                            <input ref={file} type='file' accept='image/png,image/jpeg,image/gif,image/webp' hidden onChange={(event) => void take(event.currentTarget.files)} />
                        </div>
                        {look.logo !== null && <Line id='mailx-wide' label={t('look.wide')}><input id='mailx-wide' type='range' min={24} max={320} step={4} value={look.logo_wide} onChange={(event) => set({ logo_wide: Number(event.currentTarget.value) })} /></Line>}
                        {look.logo !== null && <Switch checked={look.name} onChange={(name) => set({ name })} label={t('look.name')} />}
                        <div className='mailx-line'>
                            <span className='mailx-label'>{t('look.align')}</span>
                            <Picks label={t('look.align')} value={look.align} options={(['start', 'center'] as const).map((one) => ({ value: one, label: t(`align.${one}`) }))} onChange={(align) => set({ align })} />
                        </div>
                    </Card>
                    <Card title={t('look.footer')}>
                        <Quiet>{t('look.footer_about')}</Quiet>
                        <Tongues value={language} all={setup.languages} written={Object.keys(base.look.footer)} changed={setup.languages.filter((one) => JSON.stringify(look.footer[one] ?? []) !== JSON.stringify(base.look.footer[one] ?? []))} onChange={setLanguage} />
                        <div className='mailx-field-rich' dir={language === 'ar' ? 'rtl' : 'ltr'} lang={language}>
                            <Rich key={language} pen={pen} value={look.footer[language] ?? []} label={t('look.footer')} placeholder={answer.footers[language]} show={(piece) => ({ text: piece.k === 'panel_name' ? setup.from.name : piece.k === 'year' ? String(new Date().getFullYear()) : (piece.f ?? ''), known: true, label: t(`value.${piece.k}`) })}
                                onChange={(text) => setLook((was) => { const { [language]: _, ...rest } = was.footer; return { ...was, footer: wordsOf(text) ? { ...rest, [language]: text } : rest }; })} />
                        </div>
                        <div className='mailx-bar'>{['panel_name', 'year'].map((one) => <Small key={one} onMouseDown={(event) => event.preventDefault()} onClick={() => pen.current?.insert({ k: one, f: '' })}>{t(`value.${one}`)}</Small>)}</div>
                    </Card>
                    <Card title={t('look.others')}>
                        <Switch checked={look.all} onChange={(all) => set({ all })} label={t('look.all')} description={t('look.all_about')} />
                    </Card>
                </div>
                <aside className='mailx-beside' aria-label={t('seen.title')}><Preview seen={seen.data} error={seen.error ?? start.error} again={() => void (doc ? seen : start).refetch()} language={language} /></aside>
            </div>
            {save.error && (
                <div role='alert' className='mailx-problem'>
                    <Wrong error={save.error} />
                    {stopOf(save.error) === 'changed' && <Small onClick={() => void again().then(({ data }) => { if (!data) return; const now = { look: value(data.look), version: data.look.version }; setBase(now); setLook(now.look); save.reset(); })}>{t('save.theirs')}</Small>}
                </div>
            )}
            <SaveBar open={dirty} pending={save.isPending} onSave={() => save.mutate()} onBack={() => { setLook(base.look); save.reset(); }} />
            <Card title={t('look.writers')}>
                <Quiet>{t('look.writers_about')}</Quiet>
                <Line id='mailx-writers' label={t('look.writers_who')}>
                    <Select id='mailx-writers' multiple value={writers} options={answer.administrators.map((one) => ({ value: one.id, label: one.name }))} placeholder={t('look.writers_all')} emptyMessage={t('none_found')} onChange={(ids: (string | number)[]) => setWriters(ids.map(Number))} />
                </Line>
                {JSON.stringify([...writers].sort()) !== JSON.stringify(answer.writers.map((one) => one.id).sort()) && <div className='mailx-bar'><Button isLoading={keep.isPending} onClick={() => keep.mutate(writers)}>{t('save.go')}</Button></div>}
                <Wrong error={keep.error} />
            </Card>
        </div>
    );
}
