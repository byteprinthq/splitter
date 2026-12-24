import { Card } from '@pterodactyl/sdk';
import { sizes, things, type Line, type Shares } from './api';
import { amount, isSize } from './amounts';
import { colour } from './parts';
import { useWords } from './words';

/** What the whole has, and who has how much of it. Moves along while somebody pulls a slider. */
export default function Pool({ whole, servers, shares }: { whole: Shares; servers: Line[]; shares: Shares[] }) {
    const { t, locale } = useWords();
    const shown = things.filter((what) => isSize(what) || whole[what] > 0);

    return (
        <Card title={t('pool')} className='splitt-pool'>
            <div className='splitt:space-y-5'>
                <div className='splitt:space-y-4'>
                    {sizes.map((what) => (
                        <div key={what} className={`splitt-thing splitt-thing-${what} splitt:space-y-2`}>
                            <div className='splitt:flex splitt:items-baseline splitt:justify-between splitt:gap-4 splitt:text-sm'>
                                <span className='splitt:font-medium'>{t(what)}</span>
                                <span className='splitt:text-muted-foreground'>{whole[what] === 0 ? t('no_limit') : <bdi>{t('total', { size: amount(what, whole[what], locale) })}</bdi>}</span>
                            </div>
                            <Bar what={what} whole={whole} servers={servers} shares={shares} />
                        </div>
                    ))}
                </div>
                <div className='splitt-table splitt:overflow-x-auto'>
                    <table className='splitt:w-full splitt:text-sm'>
                        <caption className='splitt:sr-only'>{t('pool')}</caption>
                        <thead>
                            <tr className='splitt:text-muted-foreground'>
                                <th scope='col' className='splitt:pb-2 splitt:text-start splitt:font-normal'>
                                    {t('name')}
                                </th>
                                {shown.map((what) => (
                                    <th key={what} scope='col' className={`splitt:pb-2 splitt:ps-3 splitt:sm:ps-4 splitt:text-end splitt:font-normal ${isSize(what) ? '' : 'splitt:hidden splitt:sm:table-cell'}`}>
                                        {t(what)}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {servers.map((server, n) => (
                                <tr key={server.part ?? 0} style={colour(n)}>
                                    <th scope='row' className='splitt:max-w-24 splitt:py-1.5 splitt:sm:max-w-40 splitt:text-start splitt:font-medium'>
                                        <span className='splitt:flex splitt:min-w-0 splitt:items-center splitt:gap-2'>
                                            <span className='splitt-mark' aria-hidden />
                                            <bdi className='splitt:truncate' title={server.name}>
                                                {server.name}
                                            </bdi>
                                        </span>
                                    </th>
                                    {shown.map((what) => (
                                        <td key={what} className={`splitt:py-1.5 splitt:ps-3 splitt:sm:ps-4 splitt:text-end splitt:whitespace-nowrap ${isSize(what) ? '' : 'splitt:hidden splitt:sm:table-cell'}`}>
                                            {isSize(what) && shares[n]![what] === 0 ? t('no_limit') : <bdi>{amount(what, shares[n]![what], locale)}</bdi>}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </Card>
    );
}

function Bar({ what, whole, servers, shares }: { what: (typeof sizes)[number]; whole: Shares; servers: Line[]; shares: Shares[] }) {
    const { t, locale } = useWords();
    const parts = shares.slice(1).reduce((sum, one) => sum + one[what], 0);
    // Without a limit the main server's piece stands for "and more"; it is drawn as wide as all parts together.
    const wide = (n: number) => (n === 0 && whole[what] === 0 ? Math.max(1, parts) : shares[n]![what]);
    const says = servers.map((server, n) => t('share_of', { name: server.name, size: n === 0 && whole[what] === 0 ? t('no_limit') : amount(what, shares[n]![what], locale) })).join(', ');

    return (
        <div className='splitt-bar' role='img' aria-label={says}>
            {servers.map((server, n) => (
                <span key={server.part ?? 0} className={`splitt-piece${n === 0 && whole[what] === 0 ? ' splitt-piece-open' : ''}`} style={{ ...colour(n), flexGrow: wide(n) }} title={server.name} />
            ))}
        </div>
    );
}
