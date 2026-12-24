import { PageContentBlock, PageHeading, Spinner } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useWords } from '../words';
import Families from './Families';
import RulesForm from './RulesForm';

const tabs = ['families', 'rules'] as const;

export default function Main() {
    const { t, silent, dir } = useWords();
    const [tab, setTab] = useState<(typeof tabs)[number]>('families');
    const [dirty, setDirty] = useState(false);
    const go = (next: (typeof tabs)[number]) => {
        if (next === tab || (dirty && !confirm(t('leave_rules')))) return;
        setDirty(false);
        setTab(next);
    };

    if (silent) return <PageContentBlock title=''><Spinner size='large' centered /></PageContentBlock>;

    return (
        <PageContentBlock title={t('title')}>
            <div dir={dir} className='splitt-page splitt-admin splitt:space-y-6'>
                <PageHeading title={t('title')} description={t('admin_about')} />
                {(window as unknown as { SiteConfiguration?: { extensions?: { id: string }[] } }).SiteConfiguration?.extensions?.some((one) => one.id === 'plans') && <p className='splitt-plans splitt:text-sm splitt:text-muted-foreground'>{t('plans_too')}</p>}
                <div role='tablist' aria-label={t('title')} className='splitt-tabs splitt:flex splitt:gap-6 splitt:border-b splitt:border-border'>
                    {tabs.map((one, n) => (
                        <button
                            key={one}
                            type='button'
                            role='tab'
                            id={`splitt-tab-${one}`}
                            aria-selected={tab === one}
                            aria-controls='splitt-panel'
                            tabIndex={tab === one ? 0 : -1}
                            className='splitt-tab'
                            onClick={() => go(one)}
                            onKeyDown={(event) => {
                                if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
                                const next = tabs[1 - n]!;
                                go(next);
                                document.getElementById(`splitt-tab-${next}`)?.focus();
                            }}
                        >
                            {t(`tab_${one}`)}
                        </button>
                    ))}
                </div>
                <div role='tabpanel' id='splitt-panel' aria-labelledby={`splitt-tab-${tab}`} key={tab} className='splitt-rise'>
                    {tab === 'families' ? <Families /> : <RulesForm onDirty={setDirty} />}
                </div>
            </div>
        </PageContentBlock>
    );
}
