import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { named } from './named';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('admin', named(() => import('./admin/Admin')));
        screens.register('mine', named(() => import('./Mine')));
    },
});
