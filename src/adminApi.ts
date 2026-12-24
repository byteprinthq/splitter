import { http, queryClient } from '@pterodactyl/sdk';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import type { Shares, Thing } from './api';

export interface Problem {
    word: string;
    what?: Thing;
    name?: string;
}

export interface AdminFamily {
    id: number;
    name: string;
    server: number | null;
    owner: string | null;
    node: string | null;
    suspended: boolean;
    whole: Shares;
    servers: { id: number; name: string; egg: string | null; main: boolean; shares: Shares }[];
    problems: Problem[];
}

/** What a way to repair changes, before anybody decides. */
export interface Plan {
    seen: string;
    ways: Partial<Record<'book' | 'servers' | 'forget', { rows?: { name: string | null; what: Thing; before: number; after: number }[]; error?: string }>>;
}

export interface Rules {
    who: 'all' | 'eggs' | 'tags' | 'servers';
    who_eggs: number[];
    who_tags: number[];
    who_servers: number[];
    most: number;
    memory: number;
    cpu: number;
    disk: number;
    eggs: 'same' | 'chosen' | 'all';
    port_on_top: boolean;
    subusers: boolean;
    nodes: number[];
}

export interface EggRow {
    id: number;
    name: string;
    chosen: boolean;
    memory: number | null;
    cpu: number | null;
    disk: number | null;
}

export interface Named {
    id: number;
    name: string;
}

export interface RulesPage {
    rules: Rules;
    eggs: EggRow[];
    tags: Named[];
    nodes: Named[];
    servers: Named[];
}

export const base = '/api/admin/extensions/splitter';

export const useFamilies = (page: number, search: string, wrong: boolean) =>
    useQuery({
        queryKey: ['splitter', 'families', page, search, wrong],
        queryFn: async () => (await http.get<{ count: number; wrong: number; busy: number; pages: number; families: AdminFamily[] }>(`${base}/families`, { params: { page, search: search || undefined, wrong: wrong ? 1 : 0 } })).data,
        staleTime: 0,
        refetchInterval: ({ state: { data } }) => (data?.busy || data?.wrong ? 5000 : 20_000),
        placeholderData: keepPreviousData,
    });

export const useRules = () => useQuery({ queryKey: ['splitter', 'rules'], queryFn: async () => (await http.get<RulesPage>(`${base}/rules`)).data, refetchOnWindowFocus: false });

export const useServers = (search: string, on: boolean) =>
    useQuery({ queryKey: ['splitter', 'servers', search], queryFn: async () => (await http.get<Named[]>(`${base}/servers`, { params: { search } })).data, enabled: on, placeholderData: keepPreviousData });

export const usePlan = (family: number) =>
    useQuery({ queryKey: ['splitter', 'plan', family], queryFn: async () => (await http.get<Plan>(`${base}/families/${family}/repair`)).data, staleTime: 0, gcTime: 0, refetchOnWindowFocus: false });

export const forgetFamilies = () => queryClient.invalidateQueries({ queryKey: ['splitter', 'families'] });
