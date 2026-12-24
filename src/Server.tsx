import { Alert, Button, PanelLink } from '@pterodactyl/sdk';
import { SlidersHorizontal, Trash2 } from 'lucide-react';
import { things, type Family, type Line, type Shares, type State, type Thing } from './api';
import { amount, isSize, least, most } from './amounts';
import { Amount, colour, Doing } from './parts';
import { useWords } from './words';

interface Props {
    family: Family;
    n: number;
    shares: Shares[];
    state: State | undefined;
    editing: boolean;
    canRestart: boolean;
    onEdit: () => void;
    onChange: (what: Thing, value: number) => void;
    onDissolve: () => void;
    onRestart: () => void;
}

/** One server of the family: what it is doing, what it has, and what can be done with it. */
export default function Server({ family, n, shares, state, editing, canRestart, onEdit, onChange, onDissolve, onRestart }: Props) {
    const { t, locale } = useWords();
    const server = family.servers[n]!;
    const main = n === 0;
    const has = shares[n]!;
    const about = [server.egg, server.address].filter(Boolean);
    const several = new Set(family.servers.map((one) => one.node).filter(Boolean)).size > 1;
    const ending = server.status === 'ending';
    // The owner of the panel may give less than is in use.
    const more = ending ? [] : things.filter((what) => (what === 'disk' ? server.shares.disk > 0 && (state?.disk ?? 0) > server.shares.disk * 1024 * 1024 : !isSize(what) && what !== 'ports' && (server.used?.[what as 'databases' | 'backups'] ?? 0) > server.shares[what]));

    return (
        <li className={`splitt-server splitt:space-y-3 splitt:py-4 ${main ? 'splitt-server-main' : 'splitt-server-part'}`} style={colour(n)}>
            <div className='splitt:flex splitt:flex-wrap splitt:items-start splitt:justify-between splitt:gap-x-4 splitt:gap-y-3'>
                <div className='splitt:min-w-0 splitt:flex-1 splitt:basis-60 splitt:space-y-1'>
                    <p className='splitt:flex splitt:min-w-0 splitt:items-center splitt:gap-2.5'>
                        <span className='splitt-mark' aria-hidden />
                        <bdi className='splitt-name splitt:truncate splitt:font-semibold' title={server.name}>
                            {server.id && !main ? (
                                <PanelLink className='splitt-link' destination={{ to: '/server/$id', params: { id: server.id } }}>
                                    {server.name}
                                </PanelLink>
                            ) : (
                                server.name
                            )}
                        </bdi>
                        {main && <span className='splitt:shrink-0 splitt:text-sm splitt:text-muted-foreground'>{t('main')}</span>}
                    </p>
                    <p className='splitt:flex splitt:flex-wrap splitt:gap-x-4 splitt:gap-y-1 splitt:ps-5 splitt:text-sm splitt:text-muted-foreground'>
                        {(server.open || server.status) && (
                            <span className='splitt:text-foreground'>
                                <Doing status={server.status} state={state} />
                            </span>
                        )}
                        {about.map((one) => (
                            <bdi key={one}>{one}</bdi>
                        ))}
                        {several && server.node && <bdi>{server.node}</bdi>}
                    </p>
                    {ending && <p className='splitt-ending splitt:ps-5 splitt:text-sm'>{t(server.long ? 'ending_long' : 'ending_about')}</p>}
                    {more.length > 0 && <p className='splitt-holds splitt:ps-5 splitt:text-sm'>{t('holds_more', { what: more.map((what) => t(what)).join(', ') })}</p>}
                    {!ending && state?.state === 'running' && (
                        <p className='splitt-uses splitt:ps-5 splitt:text-sm splitt:text-muted-foreground'>
                            {t('uses', { memory: amount('memory', Math.round(state.memory / 1024 / 1024), locale), cpu: amount('cpu', Math.round(state.cpu), locale) })}
                        </p>
                    )}
                </div>
                {!main && (
                    <div className='splitt:flex splitt:flex-wrap splitt:gap-2'>
                        {family.can.share && !server.status?.match(/moving|suspended|installing|restoring|ending/) && (
                            <Button isSecondary className='splitt-change' aria-expanded={editing} onClick={onEdit}>
                                <SlidersHorizontal className='splitt:me-2 splitt:size-4' aria-hidden />
                                {t(editing ? 'done' : 'change')}
                            </Button>
                        )}
                        {family.can.dissolve && !server.status?.match(/moving|suspended|installing|restoring|ending/) && (
                            <Button isSecondary className='splitt-dissolve' onClick={onDissolve}>
                                <Trash2 className='splitt:me-2 splitt:size-4' aria-hidden />
                                {t('dissolve')}
                            </Button>
                        )}
                    </div>
                )}
            </div>
            {!ending && state?.old && (
                <Alert type='warning' className='splitt-old'>
                    <div className='splitt:flex splitt:flex-wrap splitt:items-center splitt:justify-between splitt:gap-3'>
                        <p>{t('old')}</p>
                        {canRestart && server.open && <Button onClick={onRestart}>{t('restart')}</Button>}
                    </div>
                </Alert>
            )}
            {main && family.servers.length > 1 && <p className='splitt:ps-5 splitt:text-sm splitt:text-muted-foreground'>{t('rest')}</p>}
            {editing && !main && !ending && (
                <div className='splitt-sliders splitt-rise splitt:grid splitt:gap-x-10 splitt:gap-y-4 splitt:ps-5 splitt:md:grid-cols-2'>
                    {things
                        .filter((what) => isSize(what) || family.whole[what] > 0)
                        .map((what) => (
                            <Amount
                                key={what}
                                what={what}
                                of={server.name}
                                value={has[what]}
                                low={least(what, server)}
                                used={isSize(what) ? 0 : (server.used?.[what] ?? 0)}
                                high={most(what, has[what], { has: shares[0]!, line: family.servers[0]! }, family.whole, family.end)}
                                onChange={(value) => onChange(what, value)}
                            />
                        ))}
                </div>
            )}
        </li>
    );
}
