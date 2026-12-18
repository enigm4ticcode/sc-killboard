import { usePage } from '@inertiajs/vue3';

type Params = Record<string, string | number>;

/** Fills {name} placeholders. */
export function fill(text: string, params: Params = {}): string {
    return text.replace(/\{(\w+)\}/g, (whole, name: string) => (name in params ? String(params[name]) : whole));
}

/**
 * The site's texts in the visitor's language (lang/<locale>/site.php, English where a translation is missing).
 * Counted texts have one key per plural form: "kills.one", "kills.few", "kills.many", "kills.other".
 */
export function useText() {
    const page = usePage();

    function t(key: string, params: Params = {}): string {
        return fill(page.props.messages[key] ?? key, params);
    }

    /** A bare number the way the language writes it. */
    function number(value: number): string {
        return new Intl.NumberFormat(page.props.locale).format(value);
    }

    function n(key: string, count: number, params: Params = {}): string {
        const form = new Intl.PluralRules(page.props.locale).select(count);
        const text = page.props.messages[`${key}.${form}`] ?? page.props.messages[`${key}.other`] ?? key;

        return fill(text, { count: number(count), ...params });
    }

    /** Splits a text at its placeholders, for sentences with links inside. */
    function parts(key: string): { text?: string; slot?: string }[] {
        return t(key)
            .split(/(\{\w+\})/)
            .filter(Boolean)
            .map((part) => (/^\{\w+\}$/.test(part) ? { slot: part.slice(1, -1) } : { text: part }));
    }

    return { t, n, number, parts };
}
