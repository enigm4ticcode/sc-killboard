<script setup lang="ts">
import { computed } from 'vue';
import { useAction } from '../app';
import type { Kill } from '../bridge';
import { shipName, t, when } from '../text';

const props = defineProps<{ kill: Kill }>();
const { run } = useAction();

const lost = computed(() => props.kill.role === 'victim');
const testServer = computed(() => !['LIVE', 'HOTFIX'].includes(props.kill.environment));
</script>

<template>
    <li class="kill" :class="{ won: kill.role === 'killer', lost }">
        <p class="display ship">
            <button v-if="kill.url" type="button" class="link" :title="t('kill.open')" @click="run('OpenKill', kill.key)">{{ shipName(kill.shipClass) }}</button>
            <template v-else>{{ shipName(kill.shipClass) }}</template>
        </p>
        <time :datetime="kill.at">{{ when(kill.at) }}</time>
        <div>
            <p>
                <strong>{{ t(`kill.${kill.role}`) }}</strong>{{ ' ' }}
                <span class="second">{{ t(`kill.${kill.role}_text`, { killer: kill.killer }) }}</span>
            </p>
            <p v-if="testServer" class="second">{{ t('kill.test_server') }}</p>
            <p v-if="kill.status === 'waiting'" class="second">{{ t('kill.waiting') }}</p>
            <p v-else-if="kill.status === 'ignored'" class="second">{{ kill.message ? t('kill.ignored_why', { message: kill.message }) : t('kill.ignored') }}</p>
        </div>
    </li>
</template>
