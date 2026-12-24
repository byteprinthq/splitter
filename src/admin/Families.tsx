import { Alert, Button, Card, Checkbox, Dialog, Empty, EmptyDescription, EmptyHeader, EmptyTitle, http, Input, PanelLink, toast, useDebouncedCallback } from '@pterodactyl/sdk';
import { useState } from 'react';
import { base, forgetFamilies, useFamilies, usePlan, type AdminFamily, type Plan, type Problem } from '../adminApi';
import { amount, isSize } from '../amounts';
import { things, why, type Thing } from '../api';
import { colour, Pending, Title } from '../parts';
import { useWords } from '../words';

/** Every split server of the panel, with a check of its sums against the servers as they really are. */
export default function Families() {
    const { t } = useWords();
    const [search, setSearch] = useState('');
    const [wrong, setWrong] = useState(false);
    const [page, setPage] = useState(1);
    const [repairing, setRepairing] = useState<AdminFamily | null>(null);
    const { data, error, refetch, isPlaceholderData } = useFamilies(page, search, wrong);
    const look = useDebouncedCallback((text: string) => {
        setSearch(text.trim());
        setPage(1);
    }, 250);

    if (!data) return <Pending error={error} again={() => void refetch()} />;
    if (!data.count && !search && !wrong)
        return (
            <Card>
                <Empty>
                    <EmptyHeader>
                        <EmptyTitle>{t('none_title')}</EmptyTitle>
                        <EmptyDescription className='splitt:text-muted-foreground'>{t('none_about')}</EmptyDescription>
                    </EmptyHeader>
                </Empty>
            </Card>
        );

    return (
        <div className='splitt-families splitt:space-y-5'>
            {data.wrong > 0 ? (
                <Alert type='warning'>{t('sums_wrong', { count: data.wrong })}</Alert>
            ) : (
                <p role='status' className='splitt-sums splitt:flex splitt:items-center splitt:gap-2.5 splitt:text-sm'>
                    <span className={`splitt-dot splitt-dot-${data.busy > 0 ? 'busy' : 'good'}`} aria-hidden />
                    {data.busy > 0 ? t('sums_busy', { count: data.busy }) : t('sums_right')}
                </p>
            )}
            <div className='splitt:flex splitt:flex-wrap splitt:items-center splitt:gap-x-6 splitt:gap-y-3'>
                <div className='splitt:min-w-0 splitt:flex-1 splitt:basis-64'>
                    <Input type='search' className='splitt:min-h-10' aria-label={t('search')} placeholder={t('search')} onChange={(event) => look(event.target.value)} />
                </div>
                <label className='splitt:flex splitt:min-h-10 splitt:cursor-pointer splitt:items-center splitt:gap-3 splitt:text-sm'>
                    <Checkbox
                        checked={wrong}
                        onChange={(on) => {
                            setWrong(on);
                            setPage(1);
                        }}
                    />
                    {t('only_wrong')}
                </label>
            </div>
            {data.families.length === 0 && <p className='splitt:py-8 splitt:text-center splitt:text-muted-foreground'>{t('not_found')}</p>}
            <ul className='splitt:space-y-4' aria-busy={isPlaceholderData}>
                {data.families.map((one) => (
                    <li key={one.id}>
                        <One family={one} onRepair={() => setRepairing(one)} />
                    </li>
                ))}
            </ul>
            {data.pages > 1 && (
                <nav className='splitt:flex splitt:flex-wrap splitt:items-center splitt:justify-between splitt:gap-3'>
                    <Button isSecondary disabled={page <= 1} onClick={() => setPage(page - 1)}>
                        {t('previous')}
                    </Button>
                    <span className='splitt:text-sm'>{t('page', { page, pages: data.pages })}</span>
                    <Button isSecondary disabled={page >= data.pages} onClick={() => setPage(page + 1)}>
                        {t('next')}
                    </Button>
                </nav>
            )}
            {repairing && <Repair family={repairing} onClose={() => setRepairing(null)} />}
        </div>
    );
}

function One({ family, onRepair }: { family: AdminFamily; onRepair: () => void }) {
    const { t, locale } = useWords();
    const shown = things.filter((what) => isSize(what) || family.whole[what] > 0);
    const size = (what: (typeof things)[number], value: number) => (isSize(what) && value === 0 ? t('no_limit') : <bdi>{amount(what, value, locale)}</bdi>);

    return (
        <Card className='splitt-family'>
            <div className='splitt:space-y-4'>
                <div className='splitt:flex splitt:flex-wrap splitt:items-start splitt:justify-between splitt:gap-3'>
                    <div className='splitt:min-w-0'>
                        <h2 className='splitt:truncate splitt:font-semibold'>
                            <bdi>{family.name}</bdi>
                        </h2>
                        <p className='splitt:flex splitt:flex-wrap splitt:gap-x-4 splitt:text-sm splitt:text-muted-foreground'>
                            {family.owner && (
                                <span>
                                    {t('owner')} <bdi>{family.owner}</bdi>
                                </span>
                            )}
                            {family.node && <bdi>{family.node}</bdi>}
                            {family.suspended && (
                                <span className='splitt:inline-flex splitt:items-center splitt:gap-2'>
                                    <span className='splitt-dot splitt-dot-bad' aria-hidden />
                                    {t('suspended')}
                                </span>
                            )}
                        </p>
                    </div>
                    {family.problems.length > 0 && <Button onClick={onRepair}>{t('repair')}</Button>}
                </div>
                {family.problems.length > 0 && <Problems all={family.problems} />}
                <div className='splitt:overflow-x-auto'>
                    <table className='splitt:w-full splitt:text-sm'>
                        <thead>
                            <tr className='splitt:text-muted-foreground'>
                                <th scope='col' className='splitt:pb-2 splitt:text-start splitt:font-normal'>
                                    {t('name')}
                                </th>
                                {shown.map((what) => (
                                    <th key={what} scope='col' className='splitt:pb-2 splitt:ps-4 splitt:text-end splitt:font-normal'>
                                        {t(what)}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {family.servers.map((one, n) => (
                                <tr key={one.id} style={colour(n)}>
                                    <th scope='row' className='splitt:max-w-64 splitt:min-w-32 splitt:py-1.5 splitt:text-start splitt:font-medium'>
                                        <span className='splitt:flex splitt:items-center splitt:gap-2'>
                                            <span className='splitt-mark' aria-hidden />
                                            <bdi className='splitt:truncate'>
                                                <PanelLink className='splitt-link' destination={{ to: '/panel/servers/$id', params: { id: String(one.id) } }}>
                                                    {one.name}
                                                </PanelLink>
                                            </bdi>
                                        </span>
                                    </th>
                                    {shown.map((what) => (
                                        <td key={what} className='splitt:py-1.5 splitt:ps-4 splitt:text-end splitt:whitespace-nowrap'>
                                            {size(what, one.shares[what])}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                        <tfoot>
                            <tr className='splitt:border-t splitt:border-border'>
                                <th scope='row' className='splitt:pt-2 splitt:text-start splitt:font-normal splitt:text-muted-foreground'>
                                    {t('whole_of')}
                                </th>
                                {shown.map((what) => (
                                    <td key={what} className='splitt:pt-2 splitt:ps-4 splitt:text-end splitt:whitespace-nowrap'>
                                        {size(what, family.whole[what])}
                                    </td>
                                ))}
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </Card>
    );
}

function Problems({ all }: { all: Problem[] }) {
    const { t } = useWords();
    return (
        <ul className='splitt-problems splitt:space-y-1 splitt:text-sm'>
            {all.map((one, n) => (
                <li key={n} className='splitt:flex splitt:items-baseline splitt:gap-2.5'>
                    <span className='splitt-dot splitt-dot-busy' aria-hidden />
                    {t(`wrong_${one.word}`, { name: one.name ?? '', what: one.what ? t(one.what) : '' })}
                </li>
            ))}
        </ul>
    );
}

/** Two ways to be right again, and one to let go. */
function Repair({ family, onClose }: { family: AdminFamily; onClose: () => void }) {
    const { t, dir } = useWords();
    const gone = family.problems.some((one) => one.word === 'main_gone');
    const ways = gone ? (['forget'] as const) : (['book', 'servers', 'forget'] as const);
    const [how, setHow] = useState<'book' | 'servers' | 'forget'>(ways[0]);
    const [busy, setBusy] = useState(false);
    const { data: plan, error, refetch, isFetching } = usePlan(family.id);
    const way = plan?.ways[how];
    const go = async () => {
        setBusy(true);
        try {
            await http.post(`${base}/families/${family.id}/repair`, { how, seen: plan?.seen }, { timeout: 120_000 });
            toast.success(t('repaired'));
            onClose();
        } catch (error) {
            toast.error(why(error));
            setBusy(false);
            // Most likely the numbers are others by now.
            void refetch();
        }
        void forgetFamilies();
    };

    return (
        <Dialog open onClose={onClose} preventExternalClose={busy} title={<Title>{t('repair_title', { name: family.name })}</Title>}>
            <div dir={dir} className='splitt-look splitt:space-y-4'>
                <Problems all={family.problems} />
                <div role='radiogroup' aria-label={t('repair')} className='splitt:space-y-2'>
                    {ways.map((one) => (
                        <label key={one} className='splitt-choice' data-picked={how === one || undefined}>
                            <input type='radio' name='splitt-how' className='splitt:sr-only' checked={how === one} onChange={() => setHow(one)} />
                            <span className='splitt:block splitt:font-medium'>{t(`repair_${one}`)}</span>
                            <span className='splitt:block splitt:text-sm splitt:text-muted-foreground'>{t(`repair_${one}_about`)}</span>
                        </label>
                    ))}
                </div>
                {!plan ? <Pending error={error} again={() => void refetch()} /> : <Changes way={way} how={how} />}
            </div>
            <Dialog.Footer>
                <Button.Text className='splitt-button' disabled={busy} onClick={onClose}>
                    {t('cancel')}
                </Button.Text>
                <Button className='splitt-button' isLoading={busy} disabled={!way?.rows || isFetching} onClick={() => void go()}>
                    {t(`repair_${how}`)}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

/** The numbers before and after, and what the choice means for good. */
function Changes({ way, how }: { way: Plan['ways'][keyof Plan['ways']]; how: 'book' | 'servers' | 'forget' }) {
    const { t, locale } = useWords();
    if (!way?.rows) return way?.error ? <Alert type='warning'>{way.error}</Alert> : null;
    const size = (what: Thing, value: number) => (isSize(what) && value === 0 ? t('no_limit') : <bdi>{amount(what, value, locale)}</bdi>);
    const same = way.rows.every((one) => one.before === one.after);

    return (
        <div className='splitt-plan splitt:space-y-3' aria-live='polite'>
            {how !== 'book' && <Alert type='warning'>{t(`repair_sure_${how}`)}</Alert>}
            {same && <p className='splitt:text-sm'>{t('repair_same')}</p>}
            {way.rows.length > 0 && (
                <table className='splitt:w-full splitt:text-sm'>
                    <thead>
                        <tr className='splitt:text-muted-foreground'>
                            <th scope='col' className='splitt:pb-2 splitt:text-start splitt:font-normal'>
                                {how === 'book' ? t('name') : t('whole_of')}
                            </th>
                            <th scope='col' className='splitt:pb-2 splitt:ps-4 splitt:text-end splitt:font-normal'>
                                {t('repair_before')}
                            </th>
                            <th scope='col' className='splitt:pb-2 splitt:ps-4 splitt:text-end splitt:font-normal'>
                                {t('repair_after')}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {way.rows.map((one, n) => (
                            <tr key={n} data-differs={one.before !== one.after || undefined}>
                                <th scope='row' className='splitt:py-1 splitt:text-start splitt:font-medium'>
                                    {one.name ? t('size_of', { what: t(one.what), name: one.name }) : t(one.what)}
                                </th>
                                <td className='splitt:py-1 splitt:ps-4 splitt:text-end splitt:whitespace-nowrap'>{size(one.what, one.before)}</td>
                                <td className='splitt-after splitt:py-1 splitt:ps-4 splitt:text-end splitt:whitespace-nowrap'>{size(one.what, one.after)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
        </div>
    );
}
