import { Button, Select, toast, useDebouncedCallback } from '@pterodactyl/sdk';
import { useState, type ReactNode } from 'react';
import { send, useChange, useRead, type Found, type Kind, type Setup } from '../api';
import { Quiet, Small } from '../ui';
import { useWords } from '../words';
import { closed, withChosen, type Draft } from './doc';
import { Editor } from './Editor';
import { Preview, useSeen } from './Preview';

/** Which of the seven languages is open, and which of them have words already. */
export function Tongues({ value, all, written, changed, onChange }: { value: string; all: string[]; written: string[]; changed: string[]; onChange: (value: string) => void }) {
    const { t } = useWords();
    return (
        <div className='mailx-picks' role='group' aria-label={t('language.which')}>
            {all.map((one) => (
                <button key={one} type='button' aria-pressed={one === value} onClick={() => onChange(one)}>
                    <span aria-hidden className={`mailx-dot mailx-dot-${changed.includes(one) ? 'warn' : written.includes(one) ? 'good' : 'off'}`} />
                    {t(`language.${one}`)}
                    <span className='mailx-hear'>{t(changed.includes(one) ? 'language.changed' : written.includes(one) ? 'language.written' : 'language.none')}</span>
                </button>
            ))}
        </div>
    );
}

/** The place where a letter is written: the letter itself, the example it is filled with, and beside it what becomes of it. */
export function Desk({ draft, other, onChange, kind, language, setup, wrong, children }: { draft: Draft; other?: Draft; onChange: (draft: Draft) => void; kind: Kind; language: string; setup: Setup; wrong?: ReactNode; children?: ReactNode }) {
    const { t } = useWords();
    const [server, setServer] = useState<number | null>(null);
    const [q, setQ] = useState('');
    const ask = useDebouncedCallback((text: string) => setQ(text), 300);
    const about = kind.values.includes('server_name');
    const found = useRead<{ found: Found[] }>(['find', 'server', q], '/find', { params: { kind: 'server', q }, on: about, keep: true });
    const doc = closed(draft);
    const seen = useSeen({ kind: kind.id, language, doc, other: other ? closed(other) : null, server });
    const test = useChange<{ to: string }>(() => send('post', '/test', { kind: kind.id, language, doc, server }), ({ to }) => toast.success(t('test.sent', { address: to })));
    const picked = seen.data?.server;
    const options = withChosen((found.data?.found ?? []).map((one) => ({ value: one.id, label: one.more ? t('editor.of', { name: one.name, owner: one.more }) : one.name })), picked && { value: picked.id, label: picked.name });
    return (
        <div className='mailx-desk'>
            <Editor draft={draft} onChange={onChange} kind={kind} language={language} setup={setup} seen={seen.data} wrong={wrong} />
            <aside className='mailx-beside' aria-label={t('seen.title')}>
                <Preview seen={seen.data} error={seen.error} again={() => void seen.refetch()} language={language} />
                {about && (
                    <div className='mailx-line'>
                        <label htmlFor='mailx-example'>{t('editor.example')}</label>
                        <Select id='mailx-example' value={picked?.id ?? null} options={options} placeholder={t('editor.example_none')} emptyMessage={t('none_found')} onSearchChange={ask} onChange={(value) => setServer(Number(value))} />
                        <Quiet>{t('editor.example_help')}</Quiet>
                    </div>
                )}
                <div className='mailx-line'>
                    <Button isSecondary color='grey' className='mailx-text' isLoading={test.isPending} onClick={() => test.mutate()}>{t('test.go')}</Button>
                    <Quiet>{t('test.about', { address: setup.me.email })}</Quiet>
                    {test.error && <Wrong error={test.error} />}
                </div>
                {children}
            </aside>
        </div>
    );
}

export const Wrong = ({ error }: { error: unknown }) => {
    const { problem } = useWords();
    return error ? <p role='alert' className='mailx-wrong'>{problem(error)}</p> : null;
};

/** What stays in sight while something is not saved. */
export function SaveBar({ open, pending, onSave, onBack }: { open: boolean; pending: boolean; onSave: () => void; onBack: () => void }) {
    const { t } = useWords();
    if (!open) return null;
    return (
        <div className='mailx-save' role='region' aria-label={t('save.open')}>
            <span>{t('save.open')}</span>
            <Small disabled={pending} onClick={onBack}>{t('save.back')}</Small>
            <Button isLoading={pending} onClick={onSave}>{t('save.go')}</Button>
        </div>
    );
}
