import { shallowRef } from 'vue';
import english from './texts/en.json';

export type TextKey = keyof typeof english;
type Texts = Record<TextKey, string>;

/** The other languages, each loaded only when it is spoken. What one leaves out is the same as in English. */
const files = import.meta.glob<Partial<Texts>>(['./texts/*.json', '!./texts/en.json'], { import: 'default' });

const spoken = shallowRef<{ language: string; texts: Texts }>({ language: 'en', texts: english });
let wanted = 'en';

/** Shows the page in this language, which the Go side has chosen. */
export async function speak(language: string): Promise<void> {
    if (language === wanted) {
        return;
    }
    wanted = language;
    const texts = { ...english, ...(await files[`./texts/${language}.json`]?.()) };
    if (language === wanted) {
        spoken.value = { language, texts };
        document.documentElement.lang = language;
    }
}

/** A text from texts/, in the language of speak. Values replace {placeholders}. */
export function t(key: TextKey, values: Record<string, string> = {}): string {
    return Object.entries(values).reduce((text, [name, value]) => text.replaceAll(`{${name}}`, value), spoken.value.texts[key]);
}

export function has(key: string): key is TextKey {
    return key in english;
}

/** The game's name for a ship, "RSI_Mantis", in a readable form. */
export function shipName(shipClass: string): string {
    return shipClass.replaceAll('_', ' ');
}

/** The time of today's kills, and the day of older ones. */
export function when(at: string): string {
    const date = new Date(at);
    const today = date.toDateString() === new Date().toDateString();
    const { language } = spoken.value;
    // The PC knows better how its own language writes a time, such as British English.
    const locale = navigator.language.split('-')[0] === language.split('-')[0] ? navigator.language : language;

    return date.toLocaleString(locale, today ? { hour: '2-digit', minute: '2-digit' } : { day: 'numeric', month: 'short' });
}
