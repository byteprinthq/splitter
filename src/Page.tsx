import { Alert, Button, Card, Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyTitle, http, PageHeading, PanelLink, ServerContentBlock, Spinner, toast, useCurrentServerRequired, useNavigationBlocker, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import AddDialog from './AddDialog';
import { address, asks, refresh, things, useFamily, useStates, why, type Family, type Line, type Piece, type Shares, type Thing } from './api';
import { amount, fits, isSize, left } from './amounts';
import AskDialog from './AskDialog';
import DissolveDialog from './DissolveDialog';
import { Pending } from './parts';
import Pool from './Pool';
import RestartDialog from './RestartDialog';
import Server from './Server';
import { useWords } from './words';
import { sure } from './step';

export default function Page() {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, silent, dir } = useWords();
    const { data, error, refetch } = useFamily(uuid);
    const [adding, setAdding] = useState(false);
    const main = data?.role === 'main' ? data : null;
    const full = main !== null && main.servers.length > main.most;

    if (silent) return <ServerContentBlock title=''><Spinner size='large' centered /></ServerContentBlock>;

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='splitt-page splitt:space-y-6'>
                <PageHeading
                    title={t('title')}
                    description={data?.role === 'part' ? undefined : t('about')}
                    actions={main?.allowed && main.can.create && main.servers.length > 1 && !full && fits(main.whole, main.servers[0]!, main.servers[0]!.shares, main.servers[0]!.least, main.port_on_top) ? <Button onClick={() => setAdding(true)}>{t('add')}</Button> : undefined}
                />
                {!data ? (
                    <Pending error={error} again={() => void refetch()} />
                ) : data.role === 'part' ? (
                    <Part piece={data} />
                ) : data.servers.length === 1 ? (
                    <Whole family={data} onAdd={() => setAdding(true)} />
                ) : (
                    <Split key={uuid} uuid={uuid} family={data} full={full} />
                )}
            </div>
            {main && adding && <AddDialog uuid={uuid} family={main} onClose={() => setAdding(false)} />}
        </ServerContentBlock>
    );
}

/** Not split yet: one sentence what this is for, and the way in. */
function Whole({ family, onAdd }: { family: Family; onAdd: () => void }) {
    const { t } = useWords();
    const may = family.allowed && family.can.create;
    return (
        <>
            <Card className='splitt-start'>
                <Empty>
                    <EmptyHeader>
                        <EmptyTitle>{t(family.allowed ? 'empty_title' : 'closed_title')}</EmptyTitle>
                        <EmptyDescription className='splitt:text-muted-foreground'>{t(!family.allowed ? 'closed_about' : may ? 'empty_about' : 'no_right')}</EmptyDescription>
                    </EmptyHeader>
                    {may && (
                        <EmptyContent>
                            <Button onClick={onAdd}>{t('add')}</Button>
                        </EmptyContent>
                    )}
                </Empty>
            </Card>
            {family.allowed && <Pool whole={family.whole} servers={family.servers} shares={family.servers.map((one) => one.shares)} />}
        </>
    );
}

function Split({ uuid, family, full }: { uuid: string; family: Family; full: boolean }) {
    const { t, dir } = useWords();
    const states = useStates(uuid).data;
    const [draft, setDraft] = useState<Record<number, Shares>>({});
    const [editing, setEditing] = useState<number | null>(null);
    const [saving, setSaving] = useState(false);
    const [asking, setAsking] = useState<string[] | null>(null);
    const [dissolving, setDissolving] = useState<Line | null>(null);
    const [restarting, setRestarting] = useState<Line[] | null>(null);
    const mayRestart = useServerPermission('control.restart');

    const parts = family.servers.slice(1);
    const changed = parts.filter((one) => draft[one.part!] && things.some((what) => draft[one.part!]![what] !== one.shares[what]));
    const now = parts.map((one) => draft[one.part!] ?? one.shares);
    const shares = [left(family.whole, now), ...now];
    const room = family.can.create && family.allowed && !full && !fits(family.whole, family.servers[0]!, shares[0]!, family.servers[0]!.least, family.port_on_top);

    // Whoever runs now learns of new memory only by a restart: said before saving, asked after it.
    const memory = changed.filter((one) => draft[one.part!]!.memory !== one.shares.memory);
    const running = [...(memory.length > 0 && family.whole.memory > 0 ? [family.servers[0]!] : []), ...memory].filter((one) => one.id && ['starting', 'running'].includes(states?.[one.id]?.state ?? ''));

    useNavigationBlocker(changed.length > 0, { confirm: sure(t('leave')) });

    const change = (one: Line, what: Thing, value: number) => setDraft((before) => ({ ...before, [one.part!]: { ...(before[one.part!] ?? one.shares), [what]: value } }));
    const save = async (agreed = false) => {
        setSaving(true);
        try {
            await http.put(
                `${address(uuid)}/shares`,
                { version: family.version, agreed, parts: Object.fromEntries(changed.map((one) => [one.part, Object.fromEntries(things.filter((what) => draft[one.part!]![what] !== one.shares[what]).map((what) => [what, draft[one.part!]![what]]))])) },
                { timeout: 120_000 },
            );
            toast.success(t('saved'));
            await refresh(uuid);
            setDraft({});
            setEditing(null);
            setAsking(null);
            if (running.length && family.can.people) setRestarting(running);
        } catch (error) {
            const names = asks(error);
            setAsking(names);
            if (!names) {
                toast.error(why(error));
                void refresh(uuid);
            }
        } finally {
            setSaving(false);
        }
    };

    return (
        <>
            {(family.unsettled || family.ending) && (
                <Alert type={family.long ? 'warning' : 'info'} className='splitt-unsettled'>
                    <div className='splitt:space-y-1'>
                        <p>{t(family.ending ? 'ending' : family.long ? 'unsettled_long' : 'unsettled')}</p>
                        {family.ending && family.long && <p>{t('ending_long')}</p>}
                    </div>
                </Alert>
            )}
            <Pool whole={family.whole} servers={family.servers} shares={shares} />
            <Card className='splitt-servers'>
                <ul className='splitt:-my-4'>
                    {family.servers.map((one, n) => (
                        <Server
                            key={one.part ?? 0}
                            family={family}
                            n={n}
                            shares={shares}
                            state={one.id ? states?.[one.id] : undefined}
                            editing={editing === one.part && n > 0}
                            canRestart={n === 0 ? mayRestart : family.can.people}
                            onEdit={() => setEditing(editing === one.part ? null : one.part)}
                            onChange={(what, value) => change(one, what, value)}
                            onDissolve={() => setDissolving(one)}
                            onRestart={() => setRestarting([one])}
                        />
                    ))}
                </ul>
            </Card>
            {!full && family.allowed && <p className='splitt-count splitt:text-sm splitt:text-muted-foreground'>{t('used', { used: family.servers.length - 1, count: family.most })}</p>}
            {full && <p className='splitt-full splitt:text-sm splitt:text-muted-foreground'>{t('enough', { count: family.most })}</p>}
            {room && <p className='splitt-no-room splitt:text-sm splitt:text-muted-foreground'>{t('no_room')}</p>}
            {changed.length > 0 && (
                <div className='splitt-unsaved splitt-rise splitt:flex splitt:flex-wrap splitt:items-center splitt:justify-between splitt:gap-3 splitt:rounded-lg splitt:border splitt:border-primary splitt:bg-card splitt:p-4'>
                    <div role='status' className='splitt:min-w-0 splitt:flex-1 splitt:basis-64 splitt:space-y-1'>
                        <p>{t('unsaved')}</p>
                        {running.length > 0 && <p className='splitt-restart-before splitt:text-sm'>{t('restart_before', { names: running.map((one) => one.name).join(', ') })}</p>}
                    </div>
                    <div className='splitt:flex splitt:gap-2'>
                        <Button.Text disabled={saving} onClick={() => setDraft({})}>
                            {t('undo')}
                        </Button.Text>
                        <Button isLoading={saving} onClick={() => void save()}>
                            {t('save')}
                        </Button>
                    </div>
                </div>
            )}
            {asking && <AskDialog names={asking} busy={saving} onClose={() => setAsking(null)} onGo={() => void save(true)} />}
            {dissolving && <DissolveDialog uuid={uuid} main={family.servers[0]!} server={dissolving} onClose={() => setDissolving(null)} onDone={() => setDraft((before) => Object.fromEntries(Object.entries(before).filter(([part]) => Number(part) !== dissolving.part)))} />}
            {restarting && <RestartDialog servers={restarting} onClose={() => setRestarting(null)} dir={dir} onDone={() => void refresh(uuid)} />}
        </>
    );
}

/** The page of a part: what it has, and where that is changed. */
function Part({ piece }: { piece: Piece }) {
    const { t, locale } = useWords();
    return (
        <Card className='splitt-part'>
            <div className='splitt:space-y-5'>
                <div className='splitt:space-y-1'>
                    <h2 className='splitt:text-lg splitt:font-semibold'>{piece.main ? t('part_title', { name: piece.main.name }) : t('part_plain')}</h2>
                    <p className='splitt:text-muted-foreground'>{t('part_about')}</p>
                </div>
                <dl className='splitt:grid splitt:grid-cols-2 splitt:gap-4 splitt:sm:grid-cols-3'>
                    {things.map((what) => (
                        <div key={what}>
                            <dt className='splitt:text-sm splitt:text-muted-foreground'>{t(what)}</dt>
                            <dd className='splitt:text-lg splitt:font-semibold'>{piece.shares[what] === 0 && !isSize(what) ? t('nothing') : <bdi>{amount(what, piece.shares[what], locale)}</bdi>}</dd>
                        </div>
                    ))}
                </dl>
                {piece.main && (
                    <PanelLink className='splitt-link' destination={{ extension: 'splitter', screen: 'main', params: { id: piece.main.open } }}>
                        {t('part_open')}
                    </PanelLink>
                )}
            </div>
        </Card>
    );
}
