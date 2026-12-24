import { Button, Checkbox, Dialog, http, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { why, type Line } from './api';
import { Title } from './parts';
import { useWords } from './words';

export default function RestartDialog({ servers, dir, onClose, onDone }: { servers: Line[]; dir: 'ltr' | 'rtl'; onClose: () => void; onDone: () => void }) {
    const { t } = useWords();
    const [picked, setPicked] = useState(() => servers.map((one) => one.uuid!));
    const [busy, setBusy] = useState(false);
    const go = async () => {
        setBusy(true);
        const done = await Promise.allSettled(picked.map((uuid) => http.post(`/api/client/servers/${uuid}/power`, { signal: 'restart' })));
        setBusy(false);
        const bad = done.find((one) => one.status === 'rejected');
        if (bad) toast.error(why(bad.reason));
        else toast.success(t('restarted'));
        onDone();
        onClose();
    };

    return (
        <Dialog open onClose={onClose} preventExternalClose={busy} title={<Title>{t('restart_title')}</Title>}>
            <div dir={dir} className='splitt-restart splitt:space-y-3'>
                <p>{t('restart_about')}</p>
                <ul>
                    {servers.map((one) => (
                        <li key={one.id}>
                            <label className='splitt:flex splitt:min-h-10 splitt:cursor-pointer splitt:items-center splitt:gap-3'>
                                <Checkbox checked={picked.includes(one.uuid!)} onChange={(on) => setPicked((before) => (on ? [...before, one.uuid!] : before.filter((uuid) => uuid !== one.uuid!)))} />
                                <bdi className='splitt:truncate'>{one.name}</bdi>
                            </label>
                        </li>
                    ))}
                </ul>
            </div>
            <Dialog.Footer>
                <Button.Text className='splitt-button' disabled={busy} onClick={onClose}>
                    {t('restart_later')}
                </Button.Text>
                <Button className='splitt-button' isLoading={busy} disabled={!picked.length} onClick={() => void go()}>
                    {t('restart')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
