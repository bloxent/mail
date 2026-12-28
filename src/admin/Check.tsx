import { Button, Card, toast } from '@pterodactyl/sdk';
import { send, useChange, useRead, type Setup } from '../api';
import { Wrong } from '../letter/Desk';
import { closed, opened, type Doc } from '../letter/doc';
import { Quiet, Row } from '../ui';
import { useWords } from '../words';

interface Finding { part: string; tone: 'good' | 'bad' | 'warn' | 'off'; word: string; about: Record<string, string | number>; detail: string | null }

export function Check({ setup }: { setup: Setup }) {
    const { t } = useWords();
    const look = useChange<{ found: Finding[] }>(() => send('post', '/check'));
    const start = useRead<{ doc: Doc }>(['start', 'test', setup.me.language], `/letters/test/${setup.me.language}/start`);
    const test = useChange<{ to: string }>(() => send('post', '/test', { kind: 'test', language: setup.me.language, doc: start.data && closed(opened(start.data.doc)) }), ({ to }) => toast.success(t('test.sent', { address: to })));
    const worst = look.data?.found.some((one) => one.tone === 'bad') ? 'bad' : look.data?.found.some((one) => one.tone === 'warn') ? 'warn' : 'good';
    return (
        <div className='mailx-stack mailx-part'>
            <Card title={t('check.title')}>
                <Quiet>{t('check.about')}</Quiet>
                <div className='mailx-bar'><Button isLoading={look.isPending} onClick={() => look.mutate()}>{t(look.data ? 'check.again' : 'check.go')}</Button></div>
                {look.isPending && <Quiet>{t('check.takes')}</Quiet>}
                <Wrong error={look.error} />
                {look.data && !look.isPending && (
                    <>
                        <p role='status'><strong>{t(`check.all_${worst}`)}</strong></p>
                        <ul className='mailx-rows'>
                            {look.data.found.map((one) => (
                                <Row key={one.part} tone={one.tone} title={t(`check.part_${one.part}`)} about={<>{t(one.word.startsWith('reason.') ? one.word : `check.${one.word}`, one.about)}{one.detail && <bdi className='mailx-detail mailx-block-detail' dir='ltr'>{one.detail}</bdi>}</>} />
                            ))}
                        </ul>
                    </>
                )}
            </Card>
            <Card title={t('test.title')}>
                <Quiet>{t('test.about', { address: setup.me.email })}</Quiet>
                <div className='mailx-bar'><Button isSecondary color='grey' className='mailx-text' disabled={!start.data} isLoading={test.isPending} onClick={() => test.mutate()}>{t('test.go')}</Button></div>
                <Wrong error={test.error ?? start.error} />
            </Card>
            <Card title={t('check.never')}>
                <p>{t('check.never_about')}</p>
            </Card>
        </div>
    );
}
