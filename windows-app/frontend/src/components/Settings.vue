<script setup lang="ts">
import { computed, ref, useTemplateRef, watch } from 'vue';
import { useAction, useApp } from '../app';
import community from '../assets/made-by-the-community.webp';
import languages from '../languages.json';
import { t, type TextKey } from '../text';
import UpdateNote from './UpdateNote.vue';

const { state } = useApp();
const log = useAction();
const telemetry = useAction();
const source = useAction();
const choice = useAction();
const language = useAction();
const account = useAction();
const pages = useAction();

/** What to say about the telemetry; null when the button to turn it on says it all. */
const telemetryIs = computed<TextKey | null>(() => {
    if (['waiting', 'live'].includes(state.telemetry.state)) {
        return 'settings.telemetry_is_on';
    }
    if (state.telemetry.state === 'locked') {
        return 'note.telemetry_locked';
    }
    if (state.telemetry.canSwitchOn) {
        return null;
    }
    if (state.telemetry.paused) {
        return 'settings.telemetry_paused';
    }
    if (state.telemetry.switchedOn) {
        if (state.telemetry.state === 'not_offered') {
            return 'settings.telemetry_missing';
        }
        // It is also off while the game is closed. The app knows when a running game has to start again first.
        return state.problem?.code === 'restart_game' ? 'settings.telemetry_restart' : 'settings.telemetry_is_on';
    }

    return 'settings.telemetry_unknown';
});

const sure = ref(false);
async function disconnect(): Promise<void> {
    await account.run('Disconnect');
    sure.value = false;
}

// The button just pressed is gone, so the keyboard and a screen reader go to what stands in its place.
const answer = useTemplateRef<HTMLElement>('answer');
watch(() => sure.value && state.account.state === 'connected', () => answer.value?.focus(), { flush: 'post' });

async function speak(event: Event): Promise<void> {
    const list = event.target as HTMLSelectElement;
    await language.run('SetLanguage', list.value);
    if (language.failure.value) {
        list.value = state.languageChoice;
    }
}

/** A choice that could not be saved, or came while another one was being saved, is not made: the checkbox goes back. */
async function set(method: 'SetStartWithWindows' | 'SetNotifications' | 'SetLogOnly', event: Event, action = choice): Promise<void> {
    const box = event.target as HTMLInputElement;
    const wanted = box.checked;
    if (action.busy.value) {
        box.checked = !wanted;
        return;
    }
    await action.run(method, wanted);
    if (action.failure.value) {
        box.checked = !wanted;
    }
}
</script>

<template>
    <div class="settings">
        <h1>{{ t('app.settings') }}</h1>

        <section class="block">
            <h2>{{ t('settings.log') }}</h2>
            <p class="second">{{ t('settings.log_text') }}</p>
            <template v-if="state.gameLog.path">
                <p class="path">{{ state.gameLog.path }}</p>
                <p class="second">{{ t(state.gameLog.automatic ? 'settings.log_automatic' : 'settings.log_chosen') }}</p>
            </template>
            <p v-else>{{ t('settings.log_none') }}</p>
            <p class="actions">
                <button type="button" class="quiet" :disabled="log.busy.value" @click="log.run('ChooseGameLog')">
                    {{ t(state.gameLog.path ? 'settings.log_choose' : 'action.choose') }}
                </button>
                <button v-if="!state.gameLog.automatic" type="button" class="link" :disabled="log.busy.value" @click="log.run('FindGame')">
                    {{ t('settings.log_find') }}
                </button>
            </p>
            <p v-if="log.failure.value" class="failure" role="alert">{{ log.failure.value }}</p>
        </section>

        <section v-if="!state.telemetry.logOnlyForAll" class="block">
            <h2>{{ t('settings.telemetry') }}</h2>
            <p class="second">{{ t('settings.telemetry_text') }}</p>
            <template v-if="!state.telemetry.logOnly">
                <p v-if="telemetryIs">{{ t(telemetryIs) }}</p>
                <button v-if="telemetryIs === 'settings.telemetry_paused'" type="button" class="quiet" :disabled="telemetry.busy.value" @click="telemetry.run('RetryTelemetry')">
                    {{ t('action.retry_telemetry') }}
                </button>
                <template v-else-if="!telemetryIs">
                    <p class="second">{{ t('settings.telemetry_file') }}</p>
                    <button type="button" class="quiet" :disabled="telemetry.busy.value" @click="telemetry.run('EnableTelemetry')">
                        {{ t('settings.telemetry_on') }}
                    </button>
                </template>
                <p v-if="telemetry.failure.value" class="failure" role="alert">{{ telemetry.failure.value }}</p>
            </template>
            <label class="check">
                <input type="checkbox" :checked="state.telemetry.logOnly" @change="set('SetLogOnly', $event, source)" />
                {{ t('settings.log_only') }}
            </label>
            <p v-if="source.failure.value" class="failure" role="alert">{{ source.failure.value }}</p>
        </section>

        <section class="block">
            <label class="check">
                <input type="checkbox" :checked="state.startWithWindows" @change="set('SetStartWithWindows', $event)" />
                {{ t('settings.start') }}
            </label>
            <label class="check">
                <input type="checkbox" :checked="state.notifications" @change="set('SetNotifications', $event)" />
                {{ t('settings.notifications') }}
            </label>
            <p v-if="choice.failure.value" class="failure" role="alert">{{ choice.failure.value }}</p>
        </section>

        <section class="block">
            <h2><label for="language">{{ t('settings.language') }}</label></h2>
            <select id="language" :value="state.languageChoice" :disabled="language.busy.value" @change="speak">
                <option value="">{{ t('settings.language_windows') }}</option>
                <option v-for="(name, code) in languages" :key="code" :value="code" :lang="code">{{ name }}</option>
            </select>
            <p v-if="language.failure.value" class="failure" role="alert">{{ language.failure.value }}</p>
        </section>

        <section class="block">
            <h2>{{ t('settings.account') }}</h2>
            <template v-if="state.account.state === 'connected'">
                <p>{{ state.account.name ? t('connect.done', { name: state.account.name }) : t('connect.done_nameless') }}</p>
                <button v-if="!sure" ref="answer" type="button" class="quiet" @click="sure = true">{{ t('settings.disconnect') }}</button>
                <template v-else>
                    <p ref="answer" tabindex="-1">{{ t('settings.disconnect_sure') }}</p>
                    <p class="actions">
                        <button type="button" class="quiet danger" :disabled="account.busy.value" @click="disconnect">{{ t('settings.disconnect_yes') }}</button>
                        <button type="button" class="link" @click="sure = false">{{ t('settings.disconnect_no') }}</button>
                    </p>
                </template>
            </template>
            <p v-else ref="answer" tabindex="-1">{{ t('settings.account_none') }}</p>
            <p v-if="account.failure.value" class="failure" role="alert">{{ account.failure.value }}</p>
        </section>

        <section class="block">
            <p>{{ t('settings.version', { version: state.version }) }}</p>
            <UpdateNote />
            <p class="actions">
                <button type="button" class="link" @click="pages.run('OpenPage', 'terms')">{{ t('settings.terms') }}</button>
                <button type="button" class="link" @click="pages.run('OpenPage', 'legal')">{{ t('settings.legal') }}</button>
            </p>
            <p v-if="pages.failure.value" class="failure" role="alert">{{ pages.failure.value }}</p>
            <div class="fan">
                <img :src="community" alt="Star Citizen, made by the community" width="72" height="72" />
                <div>
                    <p>{{ t('settings.fan_project') }}</p>
                    <p lang="en">{{ t('settings.fan') }}</p>
                </div>
            </div>
        </section>
    </div>
</template>
