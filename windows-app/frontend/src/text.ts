import texts from './texts.json';

export type TextKey = keyof typeof texts;

/** A text from texts.json, the one file with every text of the app. Values replace {placeholders}. */
export function t(key: TextKey, values: Record<string, string> = {}): string {
    return Object.entries(values).reduce((text, [name, value]) => text.replaceAll(`{${name}}`, value), texts[key]);
}

export function has(key: string): key is TextKey {
    return key in texts;
}

/** The game's name for a ship, "RSI_Mantis", in a readable form. */
export function shipName(shipClass: string): string {
    return shipClass.replaceAll('_', ' ');
}

/** The time of today's kills, and the day of older ones. */
export function when(at: string): string {
    const date = new Date(at);
    const today = date.toDateString() === new Date().toDateString();

    return date.toLocaleString(undefined, today ? { hour: '2-digit', minute: '2-digit' } : { day: 'numeric', month: 'short' });
}
