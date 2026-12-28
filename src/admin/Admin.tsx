import { PageContentBlock, PageHeading, Spinner } from '@pterodactyl/sdk';
import { useEffect, type ComponentType } from 'react';
import { useAddress } from '../address';
import { useRead, type Setup } from '../api';
import { Pending } from '../ui';
import { useWords } from '../words';
import { Check } from './Check';
import { Letters } from './Letters';
import { Look } from './Look';
import { Many } from './Many';
import { Sent } from './Sent';

const parts: Record<string, ComponentType<{ setup: Setup; open: string; go: (to: string) => void }>> = { letters: Letters, many: Many, sent: Sent, look: Look, check: Check };
const open = Object.keys(parts);

export default function Admin() {
    const { t, silent, dir } = useWords();
    const [address, go] = useAddress();
    // "letters/password": the tab, and what is open in it.
    const [chosen = '', inside = ''] = address.split('/');
    const part = open.includes(chosen) ? chosen : 'letters';
    const Part = parts[part]!;
    const setup = useRead<Setup>(['setup'], '/');
    useEffect(() => {
        document.getElementById(`mailx-tab-${part}`)?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [part, silent]);
    if (silent) return <div className='mailx-waiting'><Spinner /></div>;
    return (
        <PageContentBlock title={t('title')}>
            <div dir={dir} className='mailx-page'>
                <PageHeading title={t('title')} description={t('about')} />
                <div role='tablist' aria-label={t('title')} className='mailx-tabs'>
                    {open.map((one, n) => (
                        <button key={one} type='button' role='tab' id={`mailx-tab-${one}`} aria-selected={part === one} aria-controls='mailx-part' tabIndex={part === one ? 0 : -1} className='mailx-tab' onClick={() => go(one)}
                            onKeyDown={(event) => {
                                const right = getComputedStyle(event.currentTarget).direction === 'rtl' ? -1 : 1;
                                const step = event.key === 'ArrowRight' ? right : event.key === 'ArrowLeft' ? -right : 0;
                                if (!step) return;
                                const next = open[(n + step + open.length) % open.length]!;
                                go(next, true);
                                document.getElementById(`mailx-tab-${next}`)?.focus();
                            }}>{t(`tabs.${one}`)}</button>
                    ))}
                </div>
                <div role='tabpanel' id='mailx-part' aria-labelledby={`mailx-tab-${part}`} key={`${part}/${inside}`} className='mailx-part mailx-stack'>
                    {setup.data ? <Part setup={setup.data} open={inside} go={(to) => go(to ? `${part}/${to}` : part)} /> : <Pending error={setup.error} again={() => void setup.refetch()} />}
                </div>
            </div>
        </PageContentBlock>
    );
}
