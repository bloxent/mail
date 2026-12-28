import { Button, Card, Dialog, Input, Select, toast, useDebouncedCallback, useNavigationBlocker } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { sure } from '../address';
import { send, stopOf, aboutOf, useChange, useRead, type Audience, type Found, type OneSending, type Person, type Sending, type Setup, type State, type Who, type WhoKind } from '../api';
import { Desk, SaveBar, Tongues, Wrong } from '../letter/Desk';
import { blank, closed, opened, same, wordsOf, type Doc, type Draft } from '../letter/doc';
import { mark } from '../mark';
import { Ask, Line, Name, Pending, Picks, Quiet, Row, Small } from '../ui';
import { ago, exactly, listed, number, useWords } from '../words';

const TONES: Record<State, 'good' | 'warn' | 'bad' | 'off'> = { draft: 'off', planned: 'warn', going: 'good', paused: 'warn', stopped: 'off', done: 'good' };
const PEOPLE = { waiting: 'off', going: 'warn', sent: 'good', failed: 'bad', unsure: 'warn', left: 'off' } as const;

/** "Owners of servers on Falcon, Kestrel", the same wherever a letter to many is named. */
const useWho = () => {
    const { t, locale } = useWords();
    return (who: Who & { names: { name: string }[] }) => (who.names.length > 3 ? t('who.short', { kind: t(`who.${who.kind}`), names: listed(who.names.slice(0, 3).map((one) => one.name), locale), more: who.names.length - 3 }) : who.names.length ? t('who.named', { kind: t(`who.${who.kind}`), names: listed(who.names.map((one) => one.name), locale) }) : t(`who.${who.kind}`));
};

export function Many({ setup, open, go }: { setup: Setup; open: string; go: (to: string) => void }) {
    const id = Number(open);
    return id > 0 ? <One key={id} id={id} setup={setup} onBack={() => go('')} go={go} /> : <All go={go} />;
}

function All({ go }: { go: (to: string) => void }) {
    const { t, locale } = useWords();
    const who = useWho();
    const [page, setPage] = useState(1);
    const query = useRead<{ more: boolean; sendings: Sending[] }>(['sendings', page], '/sendings', { params: { page }, every: 10_000, keep: true });
    const make = useChange<{ id: number }>(() => send('post', '/sendings', { letters: {}, who: { kind: 'all', ids: [] } }), ({ id }) => go(String(id)));
    const about = (one: Sending) => {
        const when = one.state === 'planned' && one.plan_at ? t('many.planned_for', { when: exactly(one.plan_at * 1000, locale) }) : one.state === 'draft' ? '' : t('many.progress', { sent: number(one.counts.sent ?? 0, locale), total: number(one.total, locale) });
        return [who(one.who), when, t('many.by', { name: one.by, when: ago((one.ended_at ?? one.began_at ?? one.at) * 1000, locale) })].filter(Boolean).join('. ');
    };
    return (
        <Card title={t('many.title')}>
            <Quiet>{t('many.about')}</Quiet>
            <div className='mailx-bar'><Button isLoading={make.isPending} onClick={() => make.mutate()}>{t('many.new')}</Button></div>
            <Wrong error={make.error} />
            {!query.data ? <Pending error={query.error} again={() => void query.refetch()} /> : query.data.sendings.length === 0 ? <Quiet>{t('many.none')}</Quiet> : (
                <ul className='mailx-rows'>
                    {query.data.sendings.map((one) => (
                        <Row key={one.id} tone={one.trouble ? 'bad' : TONES[one.state]} title={<Name>{one.subject || t('many.no_subject')}</Name>} about={about(one)}>
                            <span className='mailx-tag'>{t(`state.${one.state}`)}</span>
                            <Small aria-label={t('many.open_name', { name: one.subject || t('many.no_subject') })} onClick={() => go(String(one.id))}>{t('many.open')}</Small>
                        </Row>
                    ))}
                </ul>
            )}
            <Pages page={page} more={query.data?.more ?? false} onChange={setPage} />
        </Card>
    );
}

function Pages({ page, more, onChange }: { page: number; more: boolean; onChange: (page: number) => void }) {
    const { t } = useWords();
    if (page === 1 && !more) return null;
    return (
        <div className='mailx-bar'>
            <Small disabled={page === 1} onClick={() => onChange(page - 1)}>{t('page_before')}</Small>
            <Small disabled={!more} onClick={() => onChange(page + 1)}>{t('page_after')}</Small>
        </div>
    );
}

function One({ id, setup, onBack, go }: { id: number; setup: Setup; onBack: () => void; go: (to: string) => void }) {
    const { t } = useWords();
    const query = useRead<OneSending>(['sending', id], `/sendings/${id}`, { every: 3000, keep: true });
    const one = query.data;
    if (!one) return <div className='mailx-stack'><Small onClick={onBack}>{t('many.all')}</Small><Pending error={query.error} again={() => void query.refetch()} /></div>;
    // A new name of the draft, a new form: what was typed belongs to the draft it was typed in.
    return one.state === 'draft' ? <Write one={one} setup={setup} onBack={onBack} /> : <Going one={one} onBack={onBack} go={go} />;
}

function Write({ one, setup, onBack }: { one: OneSending; setup: Setup; onBack: () => void }) {
    const { t } = useWords();
    const open = (letters: Record<string, Doc>) => Object.fromEntries(Object.entries(letters).map(([lang, doc]) => [lang, opened(doc)]));
    const [base, setBase] = useState(() => ({ letters: open(one.letters), who: { kind: one.who.kind, ids: one.who.ids } as Who, version: one.version }));
    const [letters, setLetters] = useState(base.letters);
    const [who, setWho] = useState(base.who);
    const [names, setNames] = useState(one.who.names);
    const [language, setLanguage] = useState(Object.keys(base.letters)[0] ?? setup.me.language);
    const [asked, setAsked] = useState(false);
    const [drop, setDrop] = useState(false);
    const langs = Object.keys(letters);
    const edited = langs.filter((lang) => !base.letters[lang] || !same(letters[lang]!, base.letters[lang]));
    const dirty = edited.length > 0 || Object.keys(base.letters).some((lang) => !letters[lang]) || JSON.stringify(who) !== JSON.stringify(base.who);
    useNavigationBlocker(() => dirty, { confirm: sure(t('save.leave')) });
    const save = useChange<{ version: number }>(() => send('put', `/sendings/${one.id}`, { letters: Object.fromEntries(langs.map((lang) => [lang, closed(letters[lang]!)])), who, version: base.version }), ({ version }) => setBase({ letters, who, version }));
    const remove = useChange<unknown>(() => send('delete', `/sendings/${one.id}`), onBack);
    const draft = letters[language];
    const set = (next: Draft) => setLetters((was) => ({ ...was, [language]: next }));
    const lost = stopOf(save.error) === 'changed';
    const instead = letters.en ? 'en' : setup.languages.find((lang) => letters[lang]);
    const both = language === 'ar' ? 'en' : 'ar';
    return (
        <div className='mailx-stack mailx-part'>
            <Card>
                <Small onClick={onBack}>{t('many.all')}</Small>
                <div className='mailx-top'>
                    <h2 className='mailx-grow'><Name>{(draft && wordsOf(draft.subject)) || t('many.no_subject')}</Name></h2>
                    <Button isLoading={save.isPending} disabled={!langs.length} onClick={() => (dirty ? save.mutate(undefined, { onSuccess: () => setAsked(true) }) : setAsked(true))}>{t('many.ready')}</Button>
                    <Small onClick={() => setDrop(true)}>{t('many.delete')}</Small>
                </div>
                <Quiet>{t('many.languages', { language: instead ? t(`language.${instead}`) : t('language.en') })}</Quiet>
                <Tongues value={language} all={setup.languages} written={Object.keys(base.letters)} changed={edited} onChange={setLanguage} />
                {save.error && (
                    <div role='alert' className='mailx-problem'>
                        <Wrong error={save.error} />
                        {lost && <Small onClick={() => { const kept = open(one.letters); setBase({ letters: kept, who: { kind: one.who.kind, ids: one.who.ids }, version: one.version }); setLetters(kept); setWho({ kind: one.who.kind, ids: one.who.ids }); setNames(one.who.names); save.reset(); }}>{t('save.theirs')}</Small>}
                    </div>
                )}
            </Card>
            <Choose who={who} names={names} onChange={(next, called) => { setWho(next); setNames(called); }} />
            {draft ? (
                <Desk key={language} draft={draft} other={letters[both]} onChange={set} kind={setup.many} language={language} setup={setup}>
                    {langs.length > 1 && <Small onClick={() => setLetters(({ [language]: _, ...rest }) => rest)}>{t('many.language_out')}</Small>}
                </Desk>
            ) : (
                <Card>
                    <p>{t('many.language_none', { language: t(`language.${language}`) })}</p>
                    <div className='mailx-bar'>
                        <Button onClick={() => set(blank())}>{t('many.write')}</Button>
                        {instead && <Small onClick={() => set(opened(closed(letters[instead]!)))}>{t('letters.copy', { language: t(`language.${instead}`) })}</Small>}
                    </div>
                </Card>
            )}
            <SaveBar open={dirty} pending={save.isPending} onSave={() => save.mutate()} onBack={() => { setLetters(base.letters); setWho(base.who); setNames(one.who.names); save.reset(); }} />
            {asked && <Out one={one} version={base.version} who={who} languages={langs} onClose={() => setAsked(false)} />}
            <Ask open={drop} title={t('many.delete_title')} go={t('many.delete')} danger pending={remove.isPending} error={remove.error} onClose={() => setDrop(false)} onGo={() => remove.mutate()}><p>{t('many.delete_text')}</p></Ask>
        </div>
    );
}

const WHO: WhoKind[] = ['all', 'admins', 'owners', 'node', 'egg', 'location', 'none', 'people'];
const PICKED: WhoKind[] = ['node', 'egg', 'location', 'people'];

/** Who gets this: chosen by what they have, counted, and with names. */
function Choose({ who, names, onChange }: { who: Who; names: { id: number; name: string }[]; onChange: (who: Who, names: { id: number; name: string }[]) => void }) {
    const { t, locale } = useWords();
    const [q, setQ] = useState('');
    const [list, setList] = useState(false);
    const find = useDebouncedCallback((text: string) => setQ(text), 300);
    const picks = PICKED.includes(who.kind);
    const found = useRead<{ found: Found[] }>(['find', who.kind, q], '/find', { params: { kind: who.kind, q }, on: picks, keep: true });
    const count = useAudience(who, 1, '');
    const options = (picks ? (found.data?.found ?? []) : []).map((one) => ({ value: one.id, label: one.more ? t('editor.of', { name: one.name, owner: one.more }) : one.name, textLabel: one.name }));
    for (const one of names) if (!options.some((other) => other.value === one.id)) options.push({ value: one.id, label: one.name, textLabel: one.name });
    return (
        <Card title={t('who.title')}>
            <Picks label={t('who.title')} value={who.kind} options={WHO.map((one) => ({ value: one, label: t(`who.${one}`) }))} onChange={(kind) => { setQ(''); onChange({ kind, ids: [] }, []); }} />
            {picks && (
                <div className='mailx-line'>
                    <label htmlFor='mailx-who'>{t(`who.which_${who.kind}`)}</label>
                    <Select id='mailx-who' multiple value={who.ids} options={options} placeholder={t('who.choose')} emptyMessage={t('none_found')} onSearchChange={find}
                        onChange={(value: (string | number)[]) => { const ids = value.map(Number); onChange({ kind: who.kind, ids }, ids.map((id) => ({ id, name: String(options.find((one) => one.value === id)?.textLabel ?? id) }))); }} />
                </div>
            )}
            <div className='mailx-bar'>
                <p role='status'><strong>{count.data ? t('who.count', { count: count.data.count }) : t('who.counting')}</strong> {!!count.data?.off && <span className='mailx-quiet'>{t('who.off', { count: count.data.off })}</span>}</p>
                <Small disabled={!count.data} onClick={() => setList(true)}>{t('who.names')}</Small>
            </div>
            <Wrong error={count.error} />
            <Quiet>{t('who.about')}</Quiet>
            {list && <People who={who} total={number(count.data?.count ?? 0, locale)} onClose={() => setList(false)} />}
        </Card>
    );
}

/** The count, asked for a moment after the last change. */
function useAudience(who: Who, page: number, q: string) {
    const body = JSON.stringify({ who, page, q });
    const [asked, setAsked] = useState(body);
    useEffect(() => {
        const later = setTimeout(() => setAsked(body), 250);
        return () => clearTimeout(later);
    }, [body]);
    const query = useQuery({ queryKey: ['mail', 'audience', asked], queryFn: () => send<Audience>('post', '/audience', JSON.parse(asked)), retry: false });
    // While the question is changing, the old number would be a lie.
    return asked === body ? query : { ...query, data: undefined };
}

function People({ who, total, onClose }: { who: Who; total: string; onClose: () => void }) {
    const { t, dir } = useWords();
    const [page, setPage] = useState(1);
    const [q, setQ] = useState('');
    const query = useAudience(who, page, q);
    return (
        <Dialog open title={t('who.names_title', { total })} onClose={onClose}>
            <div ref={mark} className='mailx-ask' dir={dir}>
                <Line id='mailx-people' label={t('find')}><Input id='mailx-people' value={q} onChange={(event) => { setPage(1); setQ(event.currentTarget.value); }} /></Line>
                {!query.data ? <Pending error={query.error} again={() => void query.refetch()} /> : query.data.people.length === 0 ? <Quiet>{t('none_found')}</Quiet> : (
                    <ul className='mailx-rows mailx-scroll'>
                        {query.data.people.map((one) => <Row key={one.id} tone={one.off ? 'off' : 'good'} title={<Name>{one.name}</Name>} about={<bdi>{one.email}</bdi>}>{one.off && <span className='mailx-tag'>{t('who.has_off')}</span>}</Row>)}
                    </ul>
                )}
                <Pages page={page} more={query.data?.more ?? false} onChange={setPage} />
            </div>
        </Dialog>
    );
}

/** The last question. It carries the number, and the panel only begins when that number is still true. */
function Out({ one, version, who, languages, onClose }: { one: OneSending; version: number; who: Who; languages: string[]; onClose: () => void }) {
    const { t, locale } = useWords();
    const count = useAudience(who, 1, '');
    const [later, setLater] = useState(false);
    const [when, setWhen] = useState('');
    const out = useChange<OneSending>(() => send('post', `/sendings/${one.id}/send`, { version, count: count.data!.count, at: later ? Math.floor(new Date(when).getTime() / 1000) : null }), () => { toast.success(t(later ? 'out.planned' : 'out.begun')); onClose(); });
    const many = count.data?.count ?? 0;
    const minutes = Math.max(1, Math.ceil(many <= one.hour ? many / one.minute : (many / one.hour) * 60));
    const real = stopOf(out.error) === 'count' ? Number(aboutOf(out.error).count) : null;
    useEffect(() => { if (real !== null) void count.refetch(); }, [real]);
    const ready = !!count.data && many > 0 && (!later || new Date(when).getTime() > Date.now());
    return (
        <Ask open title={t('out.title')} go={t(later ? 'out.plan' : 'out.go', { count: many })} pending={out.isPending} error={out.error ?? count.error} disabled={!ready} onClose={onClose} onGo={() => out.mutate()}>
            <p><strong>{count.data ? t('who.count', { count: many }) : t('who.counting')}</strong> {!!count.data?.off && t('who.off', { count: count.data.off })}</p>
            <Quiet>{t('out.languages', { languages: listed(languages.map((lang) => t(`language.${lang}`)), locale) })}</Quiet>
            <Picks label={t('out.when')} value={later ? 1 : 0} options={[{ value: 0, label: t('out.now') }, { value: 1, label: t('out.later') }]} onChange={(value) => setLater(value === 1)} />
            {later && <Line id='mailx-when' label={t('out.at')} help={t('out.at_help', { zone: Intl.DateTimeFormat().resolvedOptions().timeZone })}><Input id='mailx-when' type='datetime-local' value={when} onChange={(event) => setWhen(event.currentTarget.value)} /></Line>}
            {many > 0 && <Quiet>{minutes < 120 ? t('out.takes', { count: minutes }) : t('out.takes_hours', { count: Math.ceil(minutes / 60) })} {t('out.pace', { minute: one.minute, hour: one.hour })}</Quiet>}
        </Ask>
    );
}

/** A letter on its way: how far it is, what did not arrive, and the three things that can be done with it. */
function Going({ one, onBack, go }: { one: OneSending; onBack: () => void; go: (to: string) => void }) {
    const { t, locale } = useWords();
    const say = useWho();
    const [stop, setStop] = useState(false);
    const [drop, setDrop] = useState(false);
    const [state, setState] = useState('');
    const [page, setPage] = useState(1);
    const people = useRead<{ more: boolean; people: Person[] }>(['people', one.id, state, page], `/sendings/${one.id}/people`, { params: { state, page }, every: one.state === 'going' ? 3000 : false, keep: true, on: !one.cleared });
    const turn = useChange<OneSending, string>((to) => send('post', `/sendings/${one.id}/${to}`), () => setStop(false));
    const again = useChange<{ count: number }, number | null>((person) => send('post', `/sendings/${one.id}/again`, { person }), ({ count }) => toast.success(t('people.again_done', { count })));
    const copy = useChange<{ id: number }>(() => send('post', `/sendings/${one.id}/copy`), ({ id }) => go(String(id)));
    const remove = useChange<unknown>(() => send('delete', `/sendings/${one.id}`), onBack);
    const c = { waiting: 0, going: 0, sent: 0, failed: 0, unsure: 0, left: 0, ...one.counts };
    const nobody = c.sent + c.failed + c.unsure + c.left + c.going === 0;
    const does = (to: string, label: string) => <Small disabled={turn.isPending} onClick={() => turn.mutate(to)}>{label}</Small>;
    return (
        <div className='mailx-stack mailx-part'>
            <Card>
                <Small onClick={onBack}>{t('many.all')}</Small>
                <div className='mailx-top'>
                    <div className='mailx-grow'>
                        <h2><Name>{one.subject}</Name></h2>
                        <Quiet>{say(one.who)}. {t('many.by', { name: one.by, when: ago(one.at * 1000, locale) })}</Quiet>
                    </div>
                    <div className='mailx-doing'>
                        {one.state === 'planned' && does('go', t('many.send_now'))}
                        {(one.state === 'going' || one.state === 'planned') && does('pause', t('many.pause'))}
                        {one.state === 'paused' && does('go', t('many.go_on'))}
                        {['planned', 'paused'].includes(one.state) && nobody && does('back', t('many.back'))}
                        {['going', 'planned', 'paused'].includes(one.state) && <Small onClick={() => setStop(true)}>{t('many.stop')}</Small>}
                        <Small disabled={copy.isPending} onClick={() => copy.mutate()}>{t('many.copy')}</Small>
                        {['stopped', 'done'].includes(one.state) && <Small onClick={() => setDrop(true)}>{t('many.delete')}</Small>}
                    </div>
                </div>
                <p role='status'><strong>{t(`state.${one.state}`)}</strong> {one.state === 'planned' && one.plan_at ? exactly(one.plan_at * 1000, locale) : t('many.progress', { sent: number(c.sent, locale), total: number(one.total, locale) })}</p>
                <progress className='mailx-progress' max={Math.max(1, one.total)} value={one.total - c.waiting - c.going} aria-label={t('many.progress', { sent: number(c.sent, locale), total: number(one.total, locale) })} />
                {one.trouble && <p role='alert' className='mailx-wrong'>{t(['author', 'late'].includes(one.trouble) ? `trouble_of.${one.trouble}` : `reason.${one.trouble}`)}{one.hold_until ? ` ${t('many.next_try', { when: ago(one.hold_until * 1000, locale) })}` : ''}</p>}
                {one.full && !one.trouble && <Quiet>{t('many.hour_full', { count: one.hour })}</Quiet>}
                <Wrong error={turn.error ?? again.error ?? copy.error} />
            </Card>
            <Card title={t('people.title')}>
                {one.cleared ? <Quiet>{t('people.cleared')}</Quiet> : (
                    <>
                        <Picks label={t('people.title')} value={state} options={[{ value: '', label: t('people.all', { nr: number(one.total, locale) }) }, ...(['sent', 'failed', 'unsure', 'waiting', 'left'] as const).filter((what) => c[what] > 0).map((what) => ({ value: what, label: t(`people.${what}`, { nr: number(c[what], locale) }) }))]} onChange={(value) => { setPage(1); setState(value); }} />
                        {c.failed > 0 && one.state !== 'stopped' && <div className='mailx-bar'><Small disabled={again.isPending} onClick={() => again.mutate(null)}>{t('people.again_all', { count: c.failed })}</Small></div>}
                        {!people.data ? <Pending error={people.error} again={() => void people.refetch()} /> : (
                            <ul className='mailx-rows'>
                                {people.data.people.map((person) => (
                                    <Row key={person.id} tone={PEOPLE[person.state as keyof typeof PEOPLE]} title={<Name>{person.name ?? t('people.gone')}</Name>}
                                        about={<><bdi>{person.email}</bdi> {person.reason && <span>{t(`reason.${person.reason}`)}{person.detail && <> <bdi className='mailx-detail'>{person.detail}</bdi></>}</span>} {person.again_at && t('many.next_try', { when: ago(person.again_at * 1000, locale) })}</>}>
                                        <span className='mailx-tag'>{t(`person.${person.state}`)}{person.state === 'sent' && person.at ? ` ${ago(person.at * 1000, locale)}` : ''}</span>
                                        {['failed', 'unsure'].includes(person.state) && one.state !== 'stopped' && <Small disabled={again.isPending} aria-label={t('people.again_name', { name: person.name ?? '' })} onClick={() => again.mutate(person.id)}>{t('people.again')}</Small>}
                                    </Row>
                                ))}
                            </ul>
                        )}
                        <Pages page={page} more={people.data?.more ?? false} onChange={setPage} />
                    </>
                )}
            </Card>
            <Ask open={stop} title={t('many.stop_title')} go={t('many.stop')} danger pending={turn.isPending} error={turn.error} onClose={() => setStop(false)} onGo={() => turn.mutate('stop')}><p>{t('many.stop_text', { count: c.waiting })}</p></Ask>
            <Ask open={drop} title={t('many.delete_title')} go={t('many.delete')} danger pending={remove.isPending} error={remove.error} onClose={() => setDrop(false)} onGo={() => remove.mutate()}><p>{t('many.delete_text')}</p></Ask>
        </div>
    );
}
