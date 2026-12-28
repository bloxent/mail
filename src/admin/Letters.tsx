import { Button, Card, Dialog, Switch, toast, useNavigationBlocker } from '@pterodactyl/sdk';
import { useEffect, useState } from 'react';
import { sure } from '../address';
import { send, stopOf, useChange, useRead, type Listed, type Setup, type Written } from '../api';
import { Desk, SaveBar, Tongues, Wrong } from '../letter/Desk';
import { closed, opened, same, type Doc, type Draft } from '../letter/doc';
import { mark } from '../mark';
import { Ask, Dot, Name, Pending, Quiet, Row, Small } from '../ui';
import { ago, listed, useWords } from '../words';

export function Letters({ setup, open, go }: { setup: Setup; open: string; go: (to: string) => void }) {
    const { t, locale } = useWords();
    const one = setup.kinds.find((kind) => kind.id === open);
    if (one) return <Own key={one.id} kind={one} setup={setup} onBack={() => go('')} />;
    return (
        <>
            {(['panel', 'ours'] as const).map((group) => (
                <Card key={group} title={t(`letters.${group}`)}>
                    <Quiet>{t(`letters.${group}_about`)}</Quiet>
                    <ul className='mailx-rows'>
                        {setup.kinds.filter((kind) => kind.group === group).map((kind) => (
                            <Row key={kind.id} tone={kind.fault ? 'bad' : kind.on ? 'good' : 'off'} title={t(`kind.${kind.id}.name`)}
                                about={<>{t(`kind.${kind.id}.when`)} {kind.languages.length > 0 && t('letters.written', { languages: listed(kind.languages.map((lang) => t(`language.${lang.lang}`)), locale) })}
                                    {kind.fault && <span className='mailx-wrong'> {t('letters.fault', { when: ago((kind.fault_at ?? 0) * 1000, locale) })}</span>}</>}>
                                <span className='mailx-tag'>{t(group === 'panel' ? (kind.on ? 'letters.on' : 'letters.off') : kind.on ? 'letters.ours_on' : 'letters.ours_off')}</span>
                                <Small aria-label={t('letters.open_name', { name: t(`kind.${kind.id}.name`) })} onClick={() => go(kind.id)}>{t('letters.open')}</Small>
                            </Row>
                        ))}
                    </ul>
                </Card>
            ))}
            <Card title={t('letters.others')}>
                <Quiet>{t(setup.all ? 'letters.others_on' : 'letters.others_off')}</Quiet>
                {setup.others.length > 0 ? (
                    <ul className='mailx-rows'>
                        {setup.others.map((other) => <Row key={other.source} title={<Name>{other.source}</Name>} about={t('letters.other_count', { count: Number(other.many), when: ago(other.at * 1000, locale) })} />)}
                    </ul>
                ) : <Quiet>{t('letters.others_none')}</Quiet>}
            </Card>
        </>
    );
}

function Own({ kind, setup, onBack }: { kind: Listed; setup: Setup; onBack: () => void }) {
    const { t, locale, dir } = useWords();
    const query = useRead<{ on: boolean; letters: Record<string, Written> }>(['letter', kind.id], `/letters/${kind.id}`);
    const [language, setLanguage] = useState(kind.languages.some((one) => one.lang === setup.me.language) || !kind.languages.length ? setup.me.language : kind.languages[0]!.lang);
    // What is open here, and what of it is saved. A list that is asked for again never takes away what somebody is typing.
    const [drafts, setDrafts] = useState<Record<string, Draft>>({});
    const [base, setBase] = useState<Record<string, { draft: Draft; version: number }>>({});
    const [original, setOriginal] = useState<string | null>(null);
    const [drop, setDrop] = useState(false);
    const [over, setOver] = useState(false);
    const saved = query.data?.letters;
    useEffect(() => {
        if (!saved) return;
        setBase((was) => {
            const next = { ...was };
            for (const [lang, one] of Object.entries(saved)) if (!was[lang]) next[lang] = { draft: opened(one.doc), version: one.version };
            return next;
        });
    }, [saved]);
    const draft = drafts[language] ?? base[language]?.draft;
    const changed = Object.entries(drafts).filter(([lang, one]) => !base[lang] || !same(one, base[lang].draft)).map(([lang]) => lang);
    useNavigationBlocker(() => changed.length > 0, { confirm: sure(t('save.leave')) });

    const start = useChange<{ doc: Doc }, string>((lang) => send('get', `/letters/${kind.id}/${lang}/start`), ({ doc }, lang) => { setDrafts((was) => ({ ...was, [lang]: opened(doc) })); setOver(false); });
    const save = useChange<{ version: number }, string>((lang) => send('put', `/letters/${kind.id}/${lang}`, { doc: closed(drafts[lang]!), version: base[lang]?.version ?? 0 }), ({ version }, lang) => {
        setBase((was) => ({ ...was, [lang]: { draft: drafts[lang]!, version } }));
        toast.success(t('save.done'));
    });
    const flip = useChange<{ on: boolean }, boolean>((on) => send('post', `/letters/${kind.id}/switch`, { on }), ({ on }) => toast.success(t(kind.group === 'panel' ? (on ? 'letters.now_on' : 'letters.now_off') : on ? 'letters.ours_now_on' : 'letters.ours_now_off')));
    const remove = useChange<{ on: boolean }>(() => send('delete', `/letters/${kind.id}/${language}`), () => {
        setDrop(false);
        const without = <T,>(was: Record<string, T>) => Object.fromEntries(Object.entries(was).filter(([lang]) => lang !== language));
        setDrafts(without);
        setBase(without);
    });
    const look = useChange<{ html: string }>(() => send('get', `/letters/${kind.id}/original`), ({ html }) => setOriginal(html));
    if (!query.data) return <Pending error={query.error} again={() => void query.refetch()} />;

    const written = Object.keys(base);
    const on = query.data.on;
    const instead = written.includes('en') ? 'en' : setup.languages.find((lang) => written.includes(lang));
    const both = language === 'ar' ? 'en' : 'ar';
    const theirs = async () => {
        const { data } = await query.refetch();
        const kept = data?.letters[language];
        save.reset();
        setDrafts(({ [language]: _, ...rest }) => rest);
        setBase(({ [language]: _, ...rest }) => (kept ? { ...rest, [language]: { draft: opened(kept.doc), version: kept.version } } : rest));
    };
    const lost = stopOf(save.error) === 'changed';
    return (
        <div className='mailx-stack mailx-part'>
            <Card>
                <Small onClick={onBack}>{t('letters.all')}</Small>
                <div className='mailx-top'>
                    <div className='mailx-grow'>
                        <h2>{t(`kind.${kind.id}.name`)}</h2>
                        <Quiet>{t(`kind.${kind.id}.when`)}</Quiet>
                    </div>
                    <Switch checked={on} disabled={flip.isPending || (!on && !written.length)} onChange={(value) => flip.mutate(value)} label={t(kind.group === 'panel' ? 'letters.switch' : 'letters.ours_switch')} />
                </div>
                <Quiet>{t(!written.length ? 'letters.first_write' : kind.group === 'panel' ? (on ? 'letters.is_on' : 'letters.is_off') : on ? 'letters.ours_is_on' : 'letters.ours_is_off')}</Quiet>
                {kind.fault && <p role='alert' className='mailx-wrong'>{t('letters.fault_long', { when: ago((kind.fault_at ?? 0) * 1000, locale) })}</p>}
                <Wrong error={flip.error} />
                <Tongues value={language} all={setup.languages} written={written} changed={changed} onChange={(lang) => { save.reset(); setLanguage(lang); }} />
            </Card>
            {!draft ? (
                <Card>
                    <p>{t('letters.not_written', { language: t(`language.${language}`) })} {instead ? t('letters.instead', { language: t(`language.${instead}`) }) : ''}</p>
                    <div className='mailx-bar'>
                        <Button isLoading={start.isPending} onClick={() => start.mutate(language)}>{t(kind.group === 'panel' ? 'letters.write' : 'letters.ours_write')}</Button>
                        {instead && <Small onClick={() => setDrafts({ ...drafts, [language]: opened(closed(drafts[instead] ?? base[instead]!.draft)) })}>{t('letters.copy', { language: t(`language.${instead}`) })}</Small>}
                        {kind.group === 'panel' && <Small disabled={look.isPending} onClick={() => look.mutate()}>{t('letters.original')}</Small>}
                    </div>
                    <Wrong error={start.error ?? look.error} />
                </Card>
            ) : (
                <Desk key={language} draft={draft} other={drafts[both] ?? base[both]?.draft} onChange={(next) => setDrafts((was) => ({ ...was, [language]: next }))} kind={kind} language={language} setup={setup}
                    wrong={save.error && (
                        <div role='alert' className='mailx-problem'>
                            <Wrong error={save.error} />
                            {lost && <Small onClick={() => void theirs()}>{t('save.theirs')}</Small>}
                        </div>
                    )}>
                    <div className='mailx-line'>
                        {kind.group === 'panel' && <Small disabled={look.isPending} onClick={() => look.mutate()}>{t('letters.original')}</Small>}
                        <Small onClick={() => setOver(true)}>{t('letters.over')}</Small>
                        {base[language] && <Small onClick={() => setDrop(true)}>{t('letters.drop')}</Small>}
                        <Wrong error={look.error} />
                    </div>
                    {kind.must && <Quiet>{t(`letters.must_${kind.must}`)}</Quiet>}
                </Desk>
            )}
            <SaveBar open={changed.includes(language)} pending={save.isPending} onSave={() => save.mutate(language)} onBack={() => { save.reset(); setDrafts(({ [language]: _, ...rest }) => rest); }} />
            <Ask open={drop} title={t('letters.drop_title', { language: t(`language.${language}`) })} go={t('letters.drop')} danger pending={remove.isPending} error={remove.error} onClose={() => setDrop(false)} onGo={() => remove.mutate()}>
                <p>{t(written.length > 1 ? 'letters.drop_text' : 'letters.drop_last')}</p>
            </Ask>
            <Ask open={over} title={t('letters.over')} go={t('letters.over_go')} pending={start.isPending} error={start.error} onClose={() => setOver(false)} onGo={() => start.mutate(language)}>
                <p>{t('letters.over_text')}</p>
            </Ask>
            <Dialog open={original !== null} title={t('letters.original')} onClose={() => setOriginal(null)}>
                <div ref={mark} className='mailx-ask' data-large dir={dir}>
                    <Quiet>{t('letters.original_about')}</Quiet>
                    {original !== null && <iframe sandbox='' srcDoc={original} title={t('letters.original')} className='mailx-large' />}
                </div>
            </Dialog>
        </div>
    );
}
