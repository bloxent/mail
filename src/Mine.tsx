import { Card, http, PageContentBlock, PageHeading, Spinner, Switch, toast } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { answered } from './api';
import { Pending, Quiet } from './ui';
import { useWords } from './words';

interface Answer { off: boolean; address: string }
const URL = '/api/client/extensions/mail';

/** Everybody decides for themselves whether letters to many reach them. */
export default function Mine() {
    const { t, silent, dir, problem } = useWords();
    const client = useQueryClient();
    const query = useQuery({ queryKey: ['mail', 'mine'], queryFn: async () => answered<Answer>((await http.get(URL)).data), retry: false });
    const save = useMutation({ mutationFn: async (off: boolean) => answered<Answer>((await http.put(URL, { off })).data), onSuccess: (answer) => { client.setQueryData(['mail', 'mine'], answer); toast.success(t(answer.off ? 'mine.now_off' : 'mine.now_on')); }, onError: (error) => toast.error(problem(error)) });
    if (silent) return <div className='mailx-waiting'><Spinner /></div>;
    return (
        <PageContentBlock title={t('mine.title')}>
            <div dir={dir} className='mailx-page'>
                <PageHeading title={t('mine.title')} description={t('mine.about')} />
                {!query.data ? <Pending error={query.error} again={() => void query.refetch()} /> : (
                    <Card>
                        <Switch checked={!query.data.off} disabled={save.isPending} onChange={(on) => save.mutate(!on)} label={t('mine.news')} description={t('mine.news_about', { address: query.data.address })} />
                        <Quiet>{t('mine.always')}</Quiet>
                        <Quiet>{t('mine.honest')}</Quiet>
                    </Card>
                )}
            </div>
        </PageContentBlock>
    );
}
