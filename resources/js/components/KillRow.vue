<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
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
 * A kill that is in no ranking says so in a tag: it was on a test server, or it is not confirmed, or it is one too many.
 */
const props = defineProps<{ kill: Kill; side?: 'kill' | 'loss' }>();
const { t } = useText();
const { agoShort, clockTime, exact } = useTime();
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
            <span v-else-if="kill.place" class="kill-place"><LongName :name="kill.place" whole /></span>
            <span v-else class="kill-place text-ink-2">{{ t('place.unknown') }}</span>
            <span class="kill-more">
                <Link v-if="kill.system && kill.systemUrl && kill.system !== kill.place" :href="kill.systemUrl" class="kill-org"><LongName :name="kill.system" /></Link>
                <span v-if="kill.testServer" class="kill-test">{{ t('kill.test_server', { name: kill.testServer }) }}</span>
                <span v-else-if="kill.standing !== 'counted'" class="kill-test">{{ t(kill.standing === 'unconfirmed' ? 'kill.unconfirmed' : 'kill.not_counted') }}</span>
            </span>
        </td>
        <td role="cell" class="kill-victim">
            <span class="kill-role" aria-hidden="true">{{ t('table.victim') }}</span>
            <KillParty :pilot="kill.victim" :ship="kill.ship" :side="side ? undefined : 'victim'" />
        </td>
        <td role="cell" class="kill-killer">
            <span class="kill-role" aria-hidden="true">{{ t('table.killer') }}</span>
            <KillParty :pilot="kill.killer" :ship="kill.killerShip" :side="side ? undefined : 'killer'" />
        </td>
    </tr>
</template>
