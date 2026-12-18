import { usePage } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref, type Ref } from 'vue';

const UNITS: [Intl.RelativeTimeFormatUnit, number][] = [
    ['day', 86400],
    ['hour', 3600],
    ['minute', 60],
];

let clock: Ref<number> | null = null;
let timer: ReturnType<typeof setInterval> | undefined;
let users = 0;

/** One clock for the whole page, so a feed of 25 kills does not run 25 timers. */
function useClock(): Ref<number> {
    if (typeof window === 'undefined') {
        return ref(Date.now());
    }

    clock ??= ref(Date.now());

    onMounted(() => {
        if (users++ === 0) {
            clock!.value = Date.now();
            timer = setInterval(() => (clock!.value = Date.now()), 30_000);
        }
    });
    onUnmounted(() => {
        if (--users === 0) {
            clearInterval(timer);
        }
    });

    return clock;
}

/**
 * The server doesn't know the visitor's time zone. Until the first page has settled in the browser, clock times
 * and days are in UTC like the server's; from then on in the visitor's own zone.
 */
const settled = ref(false);

export function useTime() {
    const page = usePage();
    const now = useClock();
    const zone = computed(() => (settled.value ? undefined : 'UTC'));
    onMounted(() => (settled.value = true));

    /** "5 minutes ago"; older than a week becomes a date. */
    function ago(iso: string): string {
        const seconds = Math.max(0, (now.value - Date.parse(iso)) / 1000);

        if (seconds > 7 * 86400) {
            return new Intl.DateTimeFormat(page.props.locale, { dateStyle: 'medium', timeZone: zone.value }).format(new Date(iso));
        }

        const format = new Intl.RelativeTimeFormat(page.props.locale, { numeric: 'auto' });
        const [unit, size] = UNITS.find(([, length]) => seconds >= length) ?? ['second', 1];

        return unit === 'second' ? format.format(0, 'second') : format.format(-Math.floor(seconds / size), unit);
    }

    function exact(iso: string, timeZone?: string): string {
        return new Intl.DateTimeFormat(page.props.locale, { dateStyle: 'long', timeStyle: 'medium', timeZone }).format(new Date(iso));
    }

    /**
     * "December 17, 2956", the day by the clock of the game's servers (UTC): for texts that everybody has to get the
     * same, such as the description a link preview shows.
     */
    function day(iso: string): string {
        return new Intl.DateTimeFormat(page.props.locale, { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(iso));
    }

    /** "3 min. ago", for tight columns. Nothing once it is more than a day ago: the day is in the heading then. */
    function agoShort(iso: string): string {
        const seconds = Math.max(0, (now.value - Date.parse(iso)) / 1000);

        if (seconds >= 86400) {
            return '';
        }

        const format = new Intl.RelativeTimeFormat(page.props.locale, { numeric: 'auto', style: 'short' });
        const [unit, size] = UNITS.find(([, length]) => seconds >= length) ?? ['second', 1];

        return unit === 'second' ? format.format(0, 'second') : format.format(-Math.floor(seconds / size), unit);
    }

    /** "13:42" */
    function clockTime(iso: string): string {
        return new Intl.DateTimeFormat(page.props.locale, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: zone.value }).format(new Date(iso));
    }

    /** The calendar day as 2956-12-17, to tell days apart. */
    function dayKey(time: string | number): string {
        return new Intl.DateTimeFormat('en-CA', { timeZone: zone.value }).format(new Date(time));
    }

    /** "Today", "Yesterday", then "Tuesday, December 15" (with the year when it is not this one). */
    function dayName(iso: string): string {
        const day = dayKey(iso);
        const back = [0, 1].find((days) => dayKey(now.value - days * 86_400_000) === day);

        if (back !== undefined) {
            const word = new Intl.RelativeTimeFormat(page.props.locale, { numeric: 'auto' }).format(-back, 'day');

            return word.charAt(0).toLocaleUpperCase(page.props.locale) + word.slice(1);
        }

        const year = day.slice(0, 4) === dayKey(now.value).slice(0, 4) ? undefined : 'numeric';

        return new Intl.DateTimeFormat(page.props.locale, { weekday: 'long', month: 'long', day: 'numeric', year, timeZone: zone.value }).format(new Date(iso));
    }

    return { ago, agoShort, clockTime, day, dayKey, dayName, exact };
}
