import { createApp, h, reactive } from 'vue';
import App from './App.vue';
import { appKey } from './app';
import { type Bridge, wails } from './bridge';
import './theme.css';
import './style.css';

const bridge: Bridge = import.meta.env.DEV ? (await import('./mock')).mock : wails;

// The window opens with its background only and shows the page once there is something to show.
let app: { state: object } | undefined;
bridge.onState((state) => {
    if (app) {
        Object.assign(app.state, state);
        return;
    }
    const shared = { state: reactive(state), bridge };
    app = shared;
    createApp({ render: () => h(App) })
        .provide(appKey, shared)
        .mount('#app');
});
