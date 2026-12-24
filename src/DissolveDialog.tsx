import { bytesToString, Button, Dialog, http, Input, PanelLink, Spinner, toast } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { address, refresh, things, why, type Line } from './api';
import { amount } from './amounts';
import { Row, Title } from './parts';
import { useWords } from './words';

interface Backup {
    uuid: string;
    is_successful: boolean;
    bytes: number;
    created_at: string;
    completed_at: string | null;
}

/** The end of a part. Its files go with it, so a copy is offered first and the name has to be typed. */
export default function DissolveDialog({ uuid, main, server, onClose, onDone }: { uuid: string; main: Line; server: Line; onClose: () => void; onDone: () => void }) {
    const { t, dir, locale } = useWords();
    const [typed, setTyped] = useState('');
    const [busy, setBusy] = useState(false);
    // An extra port goes back to the node, not to the main server.
    const has = { ...server.shares, ports: server.shares.ports - (server.on_top ? 1 : 0) };
    const back = things.filter((what) => has[what] > 0).map((what) => [t(what), amount(what, has[what], locale)] as const);
    const go = async () => {
        setBusy(true);
        try {
            await http.post(`${address(uuid)}/parts/${server.part}/dissolve`, { name: typed }, { timeout: 120_000 });
            toast.success(t('dissolved', { name: server.name }));
            onDone();
            onClose();
        } catch (error) {
            toast.error(why(error));
            setBusy(false);
        }
        void refresh(uuid);
    };

    return (
        <Dialog open onClose={onClose} preventExternalClose={busy} title={<Title>{t('dissolve_title', { name: server.name })}</Title>}>
            <form
                id='splitt-dissolve'
                dir={dir}
                className='splitt-look splitt-dissolving splitt:space-y-5'
                onSubmit={(event) => {
                    event.preventDefault();
                    if (typed.trim() === server.name.trim() && !busy) void go();
                }}
            >
                <div className='splitt:space-y-2'>
                    <p>{t('dissolve_about', { name: main.name })}</p>
                    <ul className='splitt:flex splitt:flex-wrap splitt:gap-x-5 splitt:gap-y-1 splitt:font-medium'>
                        {back.map(([what, size]) => (
                            <li key={what}>
                                {what} <bdi>{size}</bdi>
                            </li>
                        ))}
                    </ul>
                    {server.on_top && <p>{t('dissolve_port')}</p>}
                    <p className='splitt:font-medium'>{t('dissolve_lost')}</p>
                </div>
                {server.open && <Keep server={server} />}
                <Row id='splitt-name' label={t('dissolve_type', { name: server.name })}>
                    <Input id='splitt-name' autoComplete='off' spellCheck={false} value={typed} disabled={busy} onChange={(event) => setTyped(event.target.value)} />
                </Row>
            </form>
            <Dialog.Footer>
                <Button.Text className='splitt-button' disabled={busy} onClick={onClose}>
                    {t('cancel')}
                </Button.Text>
                <Button.Danger className='splitt-button' type='submit' form='splitt-dissolve' isLoading={busy} disabled={typed.trim() !== server.name.trim()}>
                    {t('dissolve_go')}
                </Button.Danger>
            </Dialog.Footer>
        </Dialog>
    );
}

/** A backup through the panel's own ways, with their rights and limits. */
function Keep({ server }: { server: Line }) {
    const { t, locale } = useWords();
    const [busy, setBusy] = useState(false);
    const { data, refetch } = useQuery({
        queryKey: ['splitter', server.uuid, 'backups'],
        queryFn: async () => (await http.get<{ data: { attributes: Backup }[] }>(`/api/client/servers/${server.uuid}/backups`, { params: { per_page: 50 } })).data.data.map((one) => one.attributes).sort((a, b) => b.created_at.localeCompare(a.created_at)),
        enabled: server.shares.backups > 0,
        refetchInterval: ({ state }) => (state.data?.some((one) => !one.completed_at) ? 3000 : false),
        retry: false,
    });
    const last = data?.[0];
    const good = data?.find((one) => one.completed_at && one.is_successful);
    const running = last && !last.completed_at;
    const room = (data ?? []).filter((one) => !one.completed_at || one.is_successful).length < server.shares.backups;
    const act = async (work: () => Promise<unknown>) => {
        setBusy(true);
        try {
            await work();
        } catch (error) {
            toast.error(why(error));
        } finally {
            setBusy(false);
        }
    };
    const make = () =>
        act(async () => {
            await http.post(`/api/client/servers/${server.uuid}/backups`, { is_locked: false });
            await refetch();
        });
    const load = (backup: Backup) =>
        act(async () => {
            const { data } = await http.get<{ attributes: { url: string } }>(`/api/client/servers/${server.uuid}/backups/${backup.uuid}/download`);
            window.location.assign(data.attributes.url);
        });

    return (
        <section className='splitt-keep splitt:space-y-3 splitt:rounded-lg splitt:border splitt:border-border splitt:p-4'>
            <h3 className='splitt:font-semibold'>{t('keep_title')}</h3>
            {server.shares.backups === 0 ? (
                <>
                    <p className='splitt:text-sm'>{t('keep_files')}</p>
                    <PanelLink className='splitt-link' destination={{ to: '/server/$id/files', params: { id: server.id! } }}>
                        {t('keep_open')}
                    </PanelLink>
                </>
            ) : (
                <>
                    <p className='splitt:text-sm'>{t('keep_about')}</p>
                    {last?.completed_at && !last.is_successful && <p className='splitt:text-sm'>{t('keep_failed')}</p>}
                    <div className='splitt:flex splitt:flex-wrap splitt:items-center splitt:gap-3'>
                        {running ? (
                            <p role='status' className='splitt:flex splitt:items-center splitt:gap-3 splitt:text-sm'>
                                <Spinner size='small' /> {t('keep_running')}
                            </p>
                        ) : (
                            room && (
                                <Button isSecondary disabled={busy || !data} onClick={() => void make()}>
                                    {t('keep_make')}
                                </Button>
                            )
                        )}
                        {good && (
                            <>
                                <span className='splitt:text-sm'>
                                    {t('keep_ready', { date: new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(good.created_at)), size: bytesToString(good.bytes) })}
                                </span>
                                <Button isSecondary disabled={busy} onClick={() => void load(good)}>
                                    {t('keep_download')}
                                </Button>
                            </>
                        )}
                    </div>
                </>
            )}
        </section>
    );
}
