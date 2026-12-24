import { Button, Checkbox, Dialog, http, Input, Select, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { address, asks, counts, refresh, sizes, useChoices, why, type Choices, type Family, type Shares, type Thing } from './api';
import { amount, fits, isSize, least, most, start } from './amounts';
import AskDialog from './AskDialog';
import { Amount, colour, Pending, Row, Title } from './parts';
import { useWords } from './words';

/** A name, what runs on it, and how much it gets. Everything has a sensible start, so a name is enough. */
export default function AddDialog({ uuid, family, onClose }: { uuid: string; family: Family; onClose: () => void }) {
    const { t } = useWords();
    const { data, error, refetch } = useChoices(uuid);
    return data ? (
        <Form uuid={uuid} family={family} choices={data} onClose={onClose} />
    ) : (
        <Dialog open onClose={onClose} title={<Title>{t('new_title')}</Title>}>
            <Pending error={error} again={() => void refetch()} />
        </Dialog>
    );
}

function Form({ uuid, family, choices, onClose }: { uuid: string; family: Family; choices: Choices; onClose: () => void }) {
    const { t, dir, locale } = useWords();
    const main = family.servers[0]!;
    const [key] = useState(() => crypto.randomUUID?.() ?? fallback());
    const [name, setName] = useState('');
    const [egg, setEgg] = useState(() => (choices.eggs.find((one) => one.name === main.egg && !one.closed) ?? choices.eggs.find((one) => !one.closed))?.id ?? 0);
    const [node, setNode] = useState(() => choices.nodes.find((one) => one.free)?.id ?? choices.nodes[0]?.id ?? 0);
    const [answers, setAnswers] = useState<Record<string, string>>({});
    const [people, setPeople] = useState(false);
    const [busy, setBusy] = useState(false);
    const [nameless, setNameless] = useState(false);
    const [asking, setAsking] = useState<string[] | null>(null);
    const chosen = choices.eggs.find((one) => one.id === egg);
    const smallest = chosen?.least ?? main.least;
    const [shares, setShares] = useState<Shares>(() => start(family.whole, main, main.shares, smallest, family.end, family.servers.length));
    const room = fits(family.whole, main, main.shares, smallest, family.port_on_top);
    const line = { least: smallest, used: { databases: 0, backups: 0, ports: 1 } };
    // What the main server has left while this is being decided. Its own first port comes with the part when the owner says so.
    const has = Object.fromEntries(
        [...sizes, ...counts].map((what) => [what, isSize(what) && family.whole[what] === 0 ? 0 : main.shares[what] - shares[what] + (what === 'ports' && family.port_on_top ? 1 : 0)]),
    ) as Shares;

    const pickEgg = (id: number) => {
        const next = choices.eggs.find((one) => one.id === id);
        setEgg(id);
        setAnswers({});
        if (next) setShares((before) => ({ ...before, ...Object.fromEntries(sizes.map((what) => [what, Math.max(before[what], next.least[what])])) }));
    };
    const go = async (agreed = false) => {
        setBusy(true);
        try {
            await http.post(`${address(uuid)}/parts`, { key, name: name.trim(), egg, node, shares, environment: answers, people, agreed }, { timeout: 120_000 });
            toast.success(t('created', { name: name.trim() }));
            void refresh(uuid);
            onClose();
        } catch (error) {
            const names = asks(error);
            setAsking(names);
            if (!names) toast.error(why(error));
            setBusy(false);
        }
    };
    const slider = (what: Thing) => (
        <Amount key={what} what={what} value={shares[what]} low={least(what, line)} high={most(what, shares[what], { has, line: main }, family.whole, family.end)} disabled={busy} onChange={(value) => setShares((before) => ({ ...before, [what]: value }))} />
    );
    const extra = counts.filter((what) => family.whole[what] > (what === 'ports' ? 1 : 0));

    if (asking) return <AskDialog names={asking} busy={busy} onClose={() => setAsking(null)} onGo={() => void go(true)} />;
    const needs = chosen && (
        <p className='splitt:text-sm splitt:text-muted-foreground'>
            {t('own_least', { name: chosen.name, memory: amount('memory', smallest.memory, locale), cpu: amount('cpu', smallest.cpu, locale), disk: amount('disk', smallest.disk, locale) })}
        </p>
    );

    return (
        <Dialog open onClose={onClose} preventExternalClose={busy} title={<Title>{t('new_title')}</Title>}>
            <form
                id='splitt-new'
                noValidate
                dir={dir}
                style={colour(family.servers.length)}
                className='splitt-look splitt-new splitt:space-y-5'
                onSubmit={(event) => {
                    event.preventDefault();
                    if (busy || !room || !chosen) return;
                    // Our own words instead of the browser's, which speaks its own language.
                    setNameless(!name.trim());
                    if (name.trim()) void go();
                    else document.getElementById('splitt-new-name')?.focus();
                }}
            >
                <div className='splitt:space-y-1 splitt:text-muted-foreground'>
                    <p>{t('new_about', { name: main.name })}</p>
                    <p>{t('starts_empty', { name: main.name })}</p>
                </div>
                {!room ? (
                    <div className='splitt-no-room splitt:space-y-2'>
                        <p className='splitt:font-medium'>{t('no_room')}</p>
                        {needs}
                    </div>
                ) : !chosen ? (
                    <p className='splitt-no-egg splitt:font-medium'>{t('no_egg')}</p>
                ) : (
                    <>
                        <Row id='splitt-new-name' label={t('name')} wrong={nameless ? t('name_missing') : null}>
                            <Input id='splitt-new-name' autoFocus aria-required aria-invalid={nameless} aria-describedby={nameless ? 'splitt-new-name-wrong' : undefined} maxLength={191} value={name} onChange={(event) => {
                                    setName(event.target.value);
                                    setNameless(false);
                                }} />
                        </Row>
                        {choices.eggs.length > 1 && (
                            <Row id='splitt-new-egg' label={t('egg')}>
                                <Select id='splitt-new-egg' value={egg} options={choices.eggs.map((one) => ({ value: one.id, label: one.closed ? `${one.name} (${t('egg_closed')})` : one.name, disabled: one.closed }))} onChange={(id) => pickEgg(Number(id))} />
                            </Row>
                        )}
                        {chosen.ask.map((one) => (
                            <Row key={one.key} id={`splitt-ask-${one.key}`} label={<bdi>{one.name}</bdi>} help={<bdi>{one.about}</bdi>}>
                                <Input id={`splitt-ask-${one.key}`} value={answers[one.key] ?? ''} onChange={(event) => setAnswers((before) => ({ ...before, [one.key]: event.target.value }))} />
                            </Row>
                        ))}
                        {choices.nodes.length > 1 && (
                            <Row id='splitt-new-node' label={t('node')}>
                                <Select id='splitt-new-node' value={node} options={choices.nodes.map((one) => ({ value: one.id, label: one.free ? one.name : `${one.name} (${t('node_full')})`, disabled: !one.free }))} onChange={(id) => setNode(Number(id))} />
                            </Row>
                        )}
                        <div className='splitt:space-y-3'>{sizes.map(slider)}</div>
                        {needs}
                        {extra.length > 0 && (
                            <details className='splitt-more'>
                                <summary className='splitt:min-h-10 splitt:cursor-pointer splitt:py-2 splitt:text-sm splitt:font-medium'>{t('more')}</summary>
                                <div className='splitt:space-y-3 splitt:pt-2'>{extra.map(slider)}</div>
                            </details>
                        )}
                        {family.port_on_top && <p className='splitt:text-sm splitt:text-muted-foreground'>{t('port_on_top')}</p>}
                        {family.can.people && choices.people > 0 && (
                            <label className='splitt-people splitt:flex splitt:min-h-10 splitt:cursor-pointer splitt:items-start splitt:gap-3'>
                                <Checkbox className='splitt:mt-1' checked={people} onChange={setPeople} />
                                <span>
                                    <span className='splitt:block splitt:font-medium'>{t('people')}</span>
                                    <span className='splitt:block splitt:text-sm splitt:text-muted-foreground'>{t('people_about', { name: main.name })}</span>
                                </span>
                            </label>
                        )}
                    </>
                )}
            </form>
            <Dialog.Footer>
                <Button.Text className='splitt-button' disabled={busy} onClick={onClose}>
                    {t(room ? 'cancel' : 'close')}
                </Button.Text>
                {room && chosen && (
                    <Button className='splitt-button' type='submit' form='splitt-new' isLoading={busy}>
                        {t('create')}
                    </Button>
                )}
            </Dialog.Footer>
        </Dialog>
    );
}

/** A panel without https has no randomUUID in the browser. */
function fallback(): string {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6]! & 0x0f) | 0x40;
    bytes[8] = (bytes[8]! & 0x3f) | 0x80;
    const hex = [...bytes].map((one) => one.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}
