import { http } from '@pterodactyl/sdk';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { Doc, Text } from './letter/doc';

const BASE = '/api/admin/extensions/mail';

/** What the panel sends is always a set of named things. Anything else, a sign-in page of a hotel for one, is a failure and never shown as data. */
export function answered<T>(data: unknown): T {
    if (data === null || typeof data !== 'object' || Array.isArray(data)) throw Object.assign(new Error('not an answer'), { response: { status: 502 } });
    return data as T;
}

type Told = { response?: { data?: { stop?: unknown; about?: unknown } } } | null;
export const stopOf = (error: unknown): string | undefined => {
    const stop = (error as Told)?.response?.data?.stop;
    return typeof stop === 'string' ? stop : undefined;
};
export const aboutOf = (error: unknown): Record<string, string | number> => {
    const about = (error as Told)?.response?.data?.about;
    return about && typeof about === 'object' ? (about as Record<string, string | number>) : {};
};

export async function send<T>(method: 'get' | 'post' | 'put' | 'delete', path: string, body?: unknown): Promise<T> {
    return answered<T>((await http.request<T>({ method, url: `${BASE}${path}`, ...(method === 'get' ? { params: body } : { data: body }), timeout: 60_000 })).data);
}

export const useRead = <T>(key: unknown[], path: string, more: { params?: Record<string, unknown>; every?: number | false; on?: boolean; keep?: boolean } = {}) =>
    useQuery<T>({ queryKey: ['mail', ...key], queryFn: () => send<T>('get', path, more.params), refetchInterval: more.every ?? false, enabled: more.on ?? true, retry: false, placeholderData: more.keep ? keepPreviousData : undefined });

/** One change. Afterwards, when what is gone is off the page too, every list is asked for anew, except the words and the pictures of a letter. */
export function useChange<T, V = void>(what: (value: V) => Promise<T>, done?: (answer: T, value: V) => void) {
    const client = useQueryClient();
    const fresh = () => client.invalidateQueries({ queryKey: ['mail'], predicate: (query) => !['words', 'seen'].includes(String(query.queryKey[1])) });
    return useMutation({ mutationFn: what, onSuccess: (answer, value) => { done?.(answer, value); setTimeout(() => void fresh()); }, onError: () => void fresh() });
}

export interface Colours { page: string; paper: string; text: string; quiet: string; line: string; main: string; mark: string; on: string }
export interface Kind { id: string; group: 'panel' | 'ours' | 'many'; values: string[]; links: string[]; must: string | null }
export interface Listed extends Kind { on: boolean; fault: string | null; fault_at: number | null; languages: { lang: string; at: number; by: string | null }[] }
export interface Setup {
    kinds: Listed[];
    many: Kind;
    languages: string[];
    others: { source: string; many: number; at: number }[];
    colours: { light: Colours; dark: Colours };
    roost: boolean;
    all: boolean;
    head: { logo: number | null; wide: number; name: boolean; align: 'start' | 'center' };
    footers: Record<string, string>;
    falls: Record<string, Record<string, string>>;
    from: { address: string; name: string };
    me: { email: string; language: string };
    zone: string;
}
export interface Written { doc: Doc; version: number; at: number; by: string | null }
export interface Seen { light: string; dark: string; turned: string; subject: string; plain: string; values: Record<string, string | null>; server: { id: number; name: string } | null }

export type WhoKind = 'all' | 'admins' | 'owners' | 'node' | 'egg' | 'location' | 'none' | 'people';
export interface Who { kind: WhoKind; ids: number[] }
export type State = 'draft' | 'planned' | 'going' | 'paused' | 'stopped' | 'done';
export interface Sending {
    id: number;
    state: State;
    subject: string;
    who: Who & { names: { id: number; name: string }[] };
    total: number;
    version: number;
    by: string;
    plan_at: number | null;
    began_at: number | null;
    ended_at: number | null;
    hold_until: number | null;
    trouble: string | null;
    at: number;
    counts: Partial<Record<'waiting' | 'going' | 'sent' | 'failed' | 'unsure' | 'left', number>>;
    cleared: boolean;
}
export interface OneSending extends Sending { letters: Record<string, Doc>; minute: number; hour: number; full: boolean }
export interface Person { id: number; name: string | null; email: string | null; state: string; reason: string | null; detail: string | null; at: number | null; again_at: number | null }
export interface Audience { count: number; off: number; more: boolean; names: { id: number; name: string }[]; people: { id: number; name: string; email: string; off: boolean }[] }
export interface SentRow { id: number; kind: string; source: string | null; name: string | null; address: string; about: string | null; sending: number | null; state: string; reason: string | null; detail: string | null; tries: number; own: boolean; at: number; again: boolean }
export interface LookValue { colour: string | null; logo: number | null; logo_wide: number; name: boolean; align: 'start' | 'center'; footer: Record<string, Text>; all: boolean }
export interface LookAnswer { look: LookValue & { version: number }; roost: boolean; colours: { light: Colours; dark: Colours }; footers: Record<string, string>; writers: { id: number; name: string }[]; administrators: { id: number; name: string }[] }
export interface Found { id: number; name: string; more: string | null }

export const pictureUrl = (id: number) => `${BASE}/pictures/${id}`;
export async function upload(file: File): Promise<{ id: number; width: number; height: number; size: number }> {
    const form = new FormData();
    form.append('picture', file);
    return answered((await http.post(`${BASE}/pictures`, form, { timeout: 60_000 })).data);
}
