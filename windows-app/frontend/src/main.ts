import { createApp, h, reactive } from 'vue';
import App from './App.vue';
import { appKey } from './app';
import { type Bridge, type State, wails } from './bridge';
import { speak } from './text';
import './theme.css';
import './style.css';

const bridge: Bridge = import.meta.env.DEV ? (await import('./mock')).mock : wails;

// The window opens with its background only and shows the page once there is something to show.
let app: { state: State; bridge: Bridge } | undefined;
bridge.onState((state) => {
    if (app) {
        Object.assign(app.state, state);
        void speak(state.language);
        return;
    }
    const shared = { state: reactive(state), bridge };
    app = shared;
    void speak(state.language).then(() => {
        createApp({ render: () => h(App) })
            .provide(appKey, shared)
            .mount('#app');
    });
});
