import { Button, Card, Checkbox, http, Input, queryClient, Select, Switch, toast, useNavigationBlocker } from '@pterodactyl/sdk';
import { useState } from 'react';
import { base, useRules, useServers, type EggRow, type Rules, type RulesPage } from '../adminApi';
import { sizes, why } from '../api';
import { Pending, Row } from '../parts';
import { useWords } from '../words';

export default function RulesForm({ onDirty }: { onDirty: (dirty: boolean) => void }) {
    const { data, error, refetch } = useRules();
    return data ? <Form key={JSON.stringify(data.rules)} page={data} onDirty={onDirty} /> : <Pending error={error} again={() => void refetch()} />;
}

function Form({ page, onDirty }: { page: RulesPage; onDirty: (dirty: boolean) => void }) {
    const { t } = useWords();
    const [rules, setRules] = useState(page.rules);
    const [eggs, setEggs] = useState(page.eggs);
    const [names, setNames] = useState(page.servers);
    const [search, setSearch] = useState('');
    const [busy, setBusy] = useState(false);
    const found = useServers(search, rules.who === 'servers').data ?? [];
    const dirty = JSON.stringify([rules, eggs]) !== JSON.stringify([page.rules, page.eggs]);
    const known = [...names, ...found.filter((one) => !names.some(({ id }) => id === one.id))];

    useNavigationBlocker(dirty && !busy, { message: t('leave_rules') });

    const set = (next: Partial<Rules>) => {
        setRules((before) => ({ ...before, ...next }));
        onDirty(true);
    };
    const setEgg = (id: number, next: Partial<EggRow>) => {
        setEggs((before) => before.map((one) => (one.id === id ? { ...one, ...next } : one)));
        onDirty(true);
    };
    const save = async () => {
        setBusy(true);
        try {
            const { data } = await http.put<RulesPage>(`${base}/rules`, { rules, eggs: eggs.map(({ id, chosen, memory, cpu, disk }) => ({ id, chosen, memory, cpu, disk })) });
            setRules(data.rules);
            setEggs(data.eggs);
            queryClient.setQueryData(['splitter', 'rules'], data);
            onDirty(false);
            toast.success(t('rules_saved'));
        } catch (error) {
            toast.error(why(error));
        } finally {
            setBusy(false);
        }
    };
    const options = (all: { id: number; name: string }[]) => all.map((one) => ({ value: one.id, label: one.name }));
    const many = (key: 'who_eggs' | 'who_tags' | 'nodes', all: { id: number; name: string }[]) => <Select id={`splitt-${key}`} multiple value={rules[key]} options={options(all)} onChange={(ids) => set({ [key]: ids.map(Number) })} />;

    return (
        <form
            className='splitt-rules splitt:space-y-6'
            onSubmit={(event) => {
                event.preventDefault();
                void save();
            }}
        >
            <Card>
                <div className='splitt:grid splitt:gap-5 splitt:md:grid-cols-2'>
                    <Row id='splitt-who' label={t('who')}>
                        <Select id='splitt-who' value={rules.who} options={(['all', 'eggs', 'tags', 'servers'] as const).map((one) => ({ value: one, label: t(`who_${one}`) }))} onChange={(who) => set({ who: who as Rules['who'] })} />
                    </Row>
                    {rules.who === 'eggs' && (
                        <Row id='splitt-who_eggs' label={t('pick_eggs')}>
                            {many('who_eggs', page.eggs)}
                        </Row>
                    )}
                    {rules.who === 'tags' && (
                        <Row id='splitt-who_tags' label={t('pick_tags')}>
                            {many('who_tags', page.tags)}
                        </Row>
                    )}
                    {rules.who === 'servers' && (
                        <Row id='splitt-who_servers' label={t('pick_servers')}>
                            <Select
                                id='splitt-who_servers'
                                multiple
                                value={rules.who_servers}
                                options={options(known)}
                                onSearchChange={setSearch}
                                onChange={(ids) => {
                                    setNames(known.filter((one) => ids.map(Number).includes(one.id)));
                                    set({ who_servers: ids.map(Number) });
                                }}
                            />
                        </Row>
                    )}
                    <Row id='splitt-most' label={t('most')} help={t('most_about')}>
                        <Whole id='splitt-most' value={rules.most} max={50} onChange={(most) => set({ most: most ?? 1 })} />
                    </Row>
                </div>
                <div className='splitt:mt-5'>
                    <Switch checked={rules.subusers} onChange={(subusers) => set({ subusers })} label={t('subs')} description={t('subs_about')} controlPosition='end' />
                </div>
            </Card>
            <Card title={t('least')}>
                <p className='splitt:mb-4 splitt:text-sm splitt:text-muted-foreground'>{t('least_about')}</p>
                <div className='splitt:grid splitt:gap-5 splitt:sm:grid-cols-3'>
                    {sizes.map((what) => (
                        <Row key={what} id={`splitt-least-${what}`} label={`${t(what)} (${what === 'cpu' ? t('percent') : t('mb')})`}>
                            <Whole id={`splitt-least-${what}`} value={rules[what]} max={what === 'cpu' ? 100_000 : 10_000_000} onChange={(value) => set({ [what]: value ?? 1 })} />
                        </Row>
                    ))}
                </div>
            </Card>
            <Card>
                <div className='splitt:space-y-5'>
                    <div className='splitt:grid splitt:gap-5 splitt:md:grid-cols-2'>
                        <Row id='splitt-eggs' label={t('eggs_for')}>
                            <Select id='splitt-eggs' value={rules.eggs} options={(['same', 'chosen', 'all'] as const).map((one) => ({ value: one, label: t(`eggs_${one}`) }))} onChange={(next) => set({ eggs: next as Rules['eggs'] })} />
                        </Row>
                        {page.nodes.length > 1 && (
                            <Row id='splitt-nodes' label={t('nodes')} help={t('nodes_about')}>
                                {many('nodes', page.nodes)}
                            </Row>
                        )}
                    </div>
                    <Switch checked={rules.port_on_top} onChange={(port_on_top) => set({ port_on_top })} label={t('top')} description={t('top_about')} controlPosition='end' />
                </div>
            </Card>
            <Card title={t('eggs_own')}>
                <p className='splitt:mb-4 splitt:text-sm splitt:text-muted-foreground'>{t('eggs_own_about')}</p>
                <div className='splitt-eggs'>
                    <table className='splitt:w-full splitt:text-sm'>
                        <thead>
                            <tr className='splitt:text-start splitt:text-muted-foreground'>
                                {rules.eggs === 'chosen' && <th scope='col' className='splitt-egg-allowed'>{t('allowed')}</th>}
                                <th scope='col' className='splitt-egg-name'>{t('egg')}</th>
                                {sizes.map((what) => (
                                    <th key={what} scope='col'>{`${t(what)} (${what === 'cpu' ? t('percent') : t('mb')})`}</th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {eggs.map((egg) => (
                                <tr key={egg.id}>
                                    {rules.eggs === 'chosen' && (
                                        <td className='splitt-egg-allowed'>
                                            <Checkbox aria-label={`${t('allowed')}: ${egg.name}`} checked={egg.chosen} onChange={(chosen) => setEgg(egg.id, { chosen })} />
                                        </td>
                                    )}
                                    <th scope='row' className='splitt-egg-name'>
                                        <bdi>{egg.name}</bdi>
                                    </th>
                                    {sizes.map((what) => (
                                        <td key={what}>
                                            <Whole label={t('size_of', { what: t(what), name: egg.name })} hint={String(rules[what])} value={egg[what]} max={what === 'cpu' ? 100_000 : 10_000_000} onChange={(value) => setEgg(egg.id, { [what]: value })} />
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </Card>
            {dirty && (
                <div className='splitt-unsaved splitt-rise splitt:flex splitt:flex-wrap splitt:items-center splitt:justify-between splitt:gap-3 splitt:rounded-lg splitt:border splitt:border-primary splitt:bg-card splitt:p-4'>
                    <p role='status'>{t('rules_dirty')}</p>
                    <div className='splitt:flex splitt:gap-2'>
                        <Button.Text
                            disabled={busy}
                            onClick={() => {
                                setRules(page.rules);
                                setEggs(page.eggs);
                                onDirty(false);
                            }}
                        >
                            {t('undo')}
                        </Button.Text>
                        <Button type='submit' isLoading={busy}>
                            {t('save')}
                        </Button>
                    </div>
                </div>
            )}
        </form>
    );
}

/** A whole number of at least 1, or empty when there is a hint what empty means. */
function Whole({ id, label, value, hint, max, onChange }: { id?: string; label?: string; value: number | null; hint?: string; max: number; onChange: (value: number | null) => void }) {
    const [typed, setTyped] = useState<string | null>(null);
    return (
        <Input
            id={id}
            aria-label={label}
            inputMode='numeric'
            dir='ltr'
            className='splitt-number splitt:min-h-10'
            placeholder={hint}
            value={typed ?? (value === null ? '' : String(value))}
            onChange={(event) => {
                const text = event.target.value.replace(/[^\d]/g, '').slice(0, 9);
                setTyped(text);
                if (text !== '') onChange(Math.min(max, Math.max(1, Number(text))));
                else if (hint !== undefined) onChange(null);
            }}
            onBlur={() => setTyped(null)}
        />
    );
}
