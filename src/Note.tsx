import { Alert, http, PanelLink } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { base } from './adminApi';
import { useWords } from './words';

type Of = { role: 'none' } | { role: 'main' | 'part'; main: string; main_id: number | null; parts: string[] };

/** On the administrator's pages of a server: the sizes there are only half of the story when it is split. */
export const note = (about: 'build' | 'delete' | 'suspend') =>
    function Note({ data }: { data?: { params: Record<string, string> } }) {
        const id = data?.params.id;
        const { t, silent, dir } = useWords();
        const { data: of } = useQuery({ queryKey: ['splitter', 'of', id], queryFn: async () => (await http.get<Of>(`${base}/of/${id}`)).data, enabled: Boolean(id), retry: false });
        if (silent || !of || of.role === 'none') return null;
        return (
            <Alert type={about === 'delete' ? 'warning' : 'info'} className='splitt-note splitt:mb-4'>
                <div dir={dir} className='splitt:space-y-1'>
                    {of.role === 'main' ? (
                        <>
                            <p>{about === 'delete' ? t('note_delete', { count: of.parts.length + 1, names: [of.main, ...of.parts].join(', ') }) : `${t('note_main', { names: of.parts.join(', ') })} ${t(`note_${about}`)}`}</p>
                            {about === 'build' && <p>{t('note_less')}</p>}
                        </>
                    ) : (
                        <>
                            <p>{t(about === 'delete' ? 'note_part_delete' : 'note_part', { name: of.main })}</p>
                            {of.main_id !== null && (
                                <PanelLink className='splitt-link' destination={{ to: '/panel/servers/$id', params: { id: String(of.main_id) } }}>
                                    {t('part_open')}
                                </PanelLink>
                            )}
                        </>
                    )}
                </div>
            </Alert>
        );
    };
