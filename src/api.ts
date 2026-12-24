import { http, httpErrorToHuman, queryClient } from '@pterodactyl/sdk';
import { keepPreviousData, useQuery } from '@tanstack/react-query';

export const sizes = ['memory', 'cpu', 'disk'] as const;
export const counts = ['databases', 'backups', 'ports'] as const;
export const things = [...sizes, ...counts] as const;
export type Thing = (typeof things)[number];
export type Shares = Record<Thing, number>;
export type Sizes = Record<(typeof sizes)[number], number>;

export interface Line {
    /** Empty for the main server. */
    part: number | null;
    /** Empty, like the five below, for a part the reader does not get into. */
    id: string | null;
    uuid: string | null;
    name: string;
    egg: string | null;
    node: string | null;
    address: string | null;
    status: string | null;
    open: boolean;
    shares: Shares;
    least: Sizes;
    used: Record<(typeof counts)[number], number> | null;
    /** Its first port was not counted. */
    on_top: boolean;
    /** Being deleted for more than two minutes. */
    long: boolean;
}

export interface Family {
    role: 'main';
    allowed: boolean;
    can: { create: boolean; share: boolean; dissolve: boolean; people: boolean };
    version: number;
    unsettled: boolean;
    ending: boolean;
    /** The change or the deleting takes more than two minutes already. */
    long: boolean;
    most: number;
    port_on_top: boolean;
    whole: Shares;
    end: Sizes;
    servers: Line[];
}

export interface Piece {
    role: 'part';
    shares: Shares;
    /** Empty for somebody who does not get into the main server. */
    main: { name: string; open: string } | null;
}

export type State = { state: string; memory: number; disk: number; cpu: number; old: boolean } | null;

export interface Question {
    key: string;
    name: string;
    about: string;
}

export interface Choices {
    eggs: { id: number; name: string; least: Sizes; ask: Question[]; closed: boolean }[];
    nodes: { id: number; name: string; free: boolean }[];
    people: number;
}

export const address = (uuid: string) => `/api/client/servers/${uuid}/extensions/splitter`;

export const useFamily = (uuid: string) =>
    useQuery({
        queryKey: ['splitter', uuid, 'family'],
        queryFn: async () => (await http.get<Family | Piece>(address(uuid))).data,
        refetchInterval: ({ state: { data } }) => (data?.role === 'main' && (data.unsettled || data.ending || data.servers.some((one) => one.status === 'installing' || one.status === 'ending')) ? 4000 : 30_000),
        staleTime: 0,
    });

export const useStates = (uuid: string) =>
    useQuery({
        queryKey: ['splitter', uuid, 'states'],
        queryFn: async () => (await http.get<Record<string, State>>(`${address(uuid)}/states`, { timeout: 60_000 })).data,
        refetchInterval: 15_000,
        placeholderData: keepPreviousData,
    });

export const useChoices = (uuid: string) =>
    // The owner may have changed the rules a moment ago: the panel would show the old ones for 30 seconds.
    useQuery({ queryKey: ['splitter', uuid, 'choices'], queryFn: async () => (await http.get<Choices>(`${address(uuid)}/choices`)).data, staleTime: 0, gcTime: 0 });

export const refresh = (uuid: string) => queryClient.invalidateQueries({ queryKey: ['splitter', uuid] });

export const why = (error: unknown): string => httpErrorToHuman(error);

/** Names of running servers that use more memory than they would get: the panel wants a yes first. */
export const asks = (error: unknown): string[] | null => {
    const answer = (error as { response?: { status?: number; data?: { ask?: unknown } } } | null)?.response;
    return answer?.status === 409 && Array.isArray(answer.data?.ask) ? (answer.data.ask as string[]) : null;
};
