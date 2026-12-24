import { Button, Dialog } from '@pterodactyl/sdk';
import { Title } from './parts';
import { useWords } from './words';

/** Somebody uses more memory than there would be. The panel does it only after a yes. */
export default function AskDialog({ names, busy, onClose, onGo }: { names: string[]; busy: boolean; onClose: () => void; onGo: () => void }) {
    const { t, dir } = useWords();
    return (
        <Dialog open onClose={onClose} preventExternalClose={busy} title={<Title>{t('ask_title')}</Title>}>
            <p dir={dir} className='splitt-ask'>
                {t('ask_about', { names: names.join(', ') })}
            </p>
            <Dialog.Footer>
                <Button.Text className='splitt-button' disabled={busy} onClick={onClose}>
                    {t('cancel')}
                </Button.Text>
                <Button.Danger className='splitt-button' isLoading={busy} onClick={onGo}>
                    {t('ask_go')}
                </Button.Danger>
            </Dialog.Footer>
        </Dialog>
    );
}
