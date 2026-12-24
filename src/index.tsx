import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { note } from './Note';
import { useOpen } from './plans';

export default definePterodactylExtension({
    setup({ screens, slots }) {
        screens.register('main', () => import('./Page'), { visible: ({ server }) => useOpen('splitter', server) });
        screens.register('admin', () => import('./admin/Main'));
        slots.register('panel.servers.detail.build.before', note('build'));
        slots.register('panel.servers.detail.manage.before', note('suspend'));
        slots.register('panel.servers.detail.delete.before', note('delete'));
    },
});
