<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import KillParty from '@/components/KillParty.vue';
import LongName from '@/components/LongName.vue';
import ShipPicture from '@/components/ShipPicture.vue';
import { useText } from '@/composables/useText';
import { useTime } from '@/composables/useTime';
import type { Kill } from '@/types/models';

/**
 * One kill in the table. `side` is set on the pages of a pilot, an organization and a ship: the whole row is then
 * green or red. The time is the link to the kill, and it reaches over the whole row, under the other links.
 * The roles are written out because a row laid out as a grid is no longer a table row to some browsers.
 */
const props = defineProps<{ kill: Kill; side?: 'kill' | 'loss' }>();
const { t } = useText();
const { agoShort, clockTime, exact } = useTime();

const OWN = ['Combat', 'SelfDestruct', 'Collision', 'Ejection'];
const ownWay = computed(() => (OWN.includes(props.kill.reason) ? t(`reason.own.${props.kill.reason}`) : null));
</script>

<template>
    <tr role="row" class="kill" :class="side && `is-${side}`">
        <td role="cell" class="kill-time">
            <strong v-if="side" class="display" :class="side === 'kill' ? 'text-kill' : 'text-loss'">{{ t(`row.${side}`) }}</strong>
            <Link :href="kill.url" class="kill-open" :class="{ display: !side }"
                ><time :datetime="kill.destroyedAt" :title="exact(kill.destroyedAt)" data-allow-mismatch>{{ clockTime(kill.destroyedAt) }}</time
                ><span class="sr-only">, {{ t('kill.open') }}</span></Link
            >
            <span v-if="!side" class="kill-ago" data-allow-mismatch>{{ agoShort(kill.destroyedAt) }}</span>
        </td>
        <td role="cell" class="kill-picture"><ShipPicture :ship="kill.ship" :alt="kill.ship.name" class="cut size-full [--cut:0.625rem]" /></td>
        <td role="cell" class="kill-where">
            <Link v-if="kill.place && kill.placeUrl" :href="kill.placeUrl" class="kill-place"><LongName :name="kill.place" /></Link>
            <span v-else class="kill-place" :class="{ 'text-ink-2': !kill.place }">{{ kill.place ?? t('place.unknown') }}</span>
            <span class="kill-more">
                <Link v-if="kill.system && kill.systemUrl && kill.system !== kill.place" :href="kill.systemUrl" class="kill-org">{{ kill.system }}</Link>
                <span v-if="kill.testServer" class="kill-test">{{ t('kill.test_server', { name: kill.testServer }) }}</span>
            </span>
        </td>
        <td role="cell" class="kill-victim">
            <span class="kill-role" aria-hidden="true">{{ t('table.victim') }}</span>
            <KillParty :pilot="kill.victim" :ship="kill.ship" :side="side ? undefined : 'victim'" />
        </td>
        <td role="cell" class="kill-killer">
            <span class="kill-role" aria-hidden="true">{{ kill.ownLoss ? '' : t('table.killer') }}</span>
            <div v-if="kill.ownLoss" class="kill-party">
                <span class="kill-name font-semibold">{{ ownWay ?? t('kill.no_killer') }}</span>
                <span v-if="ownWay" class="kill-more"><span class="kill-org">{{ t('kill.no_killer') }}</span></span>
            </div>
            <KillParty v-else :pilot="kill.killer" :ship="kill.killerShip" :side="side ? undefined : 'killer'" />
        </td>
    </tr>
</template>
