<script setup lang="ts">
import { computed } from 'vue';
import KillRow from '@/components/KillRow.vue';
import { useText } from '@/composables/useText';
import { useTime } from '@/composables/useTime';
import type { Kill } from '@/types/models';

/** The kill table: one row per kill, newest first, under a heading for each day. */
const props = defineProps<{ kills: Kill[]; label: string; sideOf?: (kill: Kill) => 'kill' | 'loss' }>();
const { t } = useText();
const { dayKey, dayName, dayDate } = useTime();

const days = computed(() => {
    const groups: { key: string; name: string; date: string; kills: Kill[] }[] = [];

    for (const kill of props.kills) {
        const key = dayKey(kill.destroyedAt);

        if (groups.at(-1)?.key !== key) {
            groups.push({ key, name: dayName(kill.destroyedAt), date: dayDate(kill.destroyedAt), kills: [] });
        }

        groups.at(-1)!.kills.push(kill);
    }

    return groups;
});

// Kills that arrive while the page is open light up once; those it opened with do not.
const newestAtFirst = Math.max(0, ...props.kills.map((kill) => kill.id));
</script>

<template>
    <div class="kills-box">
        <table role="table" class="kills" :aria-label="label">
            <thead role="rowgroup">
                <tr role="row">
                    <th role="columnheader" scope="col">{{ t('table.time') }}</th>
                    <th role="columnheader" scope="col">{{ t('table.ship') }}</th>
                    <th role="columnheader" scope="col">{{ t('table.where') }}</th>
                    <th role="columnheader" scope="col">{{ t('table.victim') }}</th>
                    <th role="columnheader" scope="col">{{ t('table.killer') }}</th>
                </tr>
            </thead>
            <tbody v-for="day in days" :key="day.key" role="rowgroup">
                <tr role="row" class="kills-day">
                    <th role="rowheader" scope="rowgroup" colspan="5" aria-colspan="5"
                        ><span class="display" data-allow-mismatch>{{ day.name }}</span> <span v-if="day.date" class="ml-1.5 font-normal text-ink-2" data-allow-mismatch>{{ day.date }}</span></th
                    >
                </tr>
                <KillRow v-for="kill in day.kills" :key="kill.id" :kill="kill" :side="sideOf?.(kill)" :class="{ arrived: kill.id > newestAtFirst }" />
            </tbody>
        </table>
    </div>
</template>
