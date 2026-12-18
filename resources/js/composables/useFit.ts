/**
 * How wide the letters of the site's typeface are, in hundredths of an em, rounded up. Names are set in weights
 * from 500 to 800, which differ by a hundredth or two; this is the widest of them. Measured in a browser with the
 * measureText() of a canvas: measure again if the typeface changes.
 */
const LETTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 _-.\'’,&/()+:!';
const HUNDREDTHS = [
    57, 59, 47, 59, 56, 45, 59, 60, 30, 30, 59, 30, 88, 60, 58, 59, 59, 43, 51, 43, 60, 56, 86, 58, 60, 54,
    70, 68, 58, 69, 61, 57, 68, 73, 33, 43, 70, 54, 91, 73, 72, 65, 72, 68, 63, 60, 71, 67, 99, 70, 66, 62,
    67, 41, 62, 61, 66, 63, 67, 58, 69, 67,
    26, 40, 38, 33, 30, 32, 33, 74, 43, 38, 38, 54, 33, 36,
];
const WIDTHS = new Map([...LETTERS].map((letter, index) => [letter, HUNDREDTHS[index]]));

/**
 * The width of a text in em. A letter the table does not have counts as a whole em: that is right for Chinese
 * and Korean, and for the rest it errs toward smaller type instead of a name that does not fit.
 */
export function widthInEm(text: string): number {
    let hundredths = 0;

    for (const letter of text) {
        hundredths += WIDTHS.get(letter) ?? 100;
    }

    return hundredths / 100;
}

/**
 * The width a headline has to make room for, in em, so that its name stays on one line: that of the name, and two
 * hundredths to spare for the rounding of a browser.
 */
export function fitWidth(name: string): number {
    return Math.round(widthInEm(name) * 102) / 100 || 1;
}

/** Where a name may go on to a second line, the best kind first: between words, after "_" or "-", where a capital or a number begins. */
const BREAKS = [
    (before: string, after: string): boolean => /\s/.test(before) && !/\s/.test(after),
    (before: string, after: string): boolean => '_-'.includes(before) && !'_-'.includes(after),
    (before: string, after: string): boolean => (/[\p{Ll}\d]/u.test(before) && /\p{Lu}/u.test(after)) || (/\p{L}/u.test(before) && /\d/.test(after)),
];

/**
 * How a name that needs two lines is broken: at the place that makes the longer of the two lines the shortest,
 * unless the other line would then hold less than three tenths of the name. `share` is how much of the name the
 * longer line holds, which decides the size of the type. A name with no such place breaks where the line ends:
 * type that fits six tenths of it on a line leaves four tenths for the second.
 */
export function twoLines(name: string): { lines: string[]; share: number } {
    const whole = widthInEm(name);

    for (const breaksBetween of BREAKS) {
        let best: string[] | null = null;
        let longest = whole * 0.7;

        for (let at = 1; at < name.length; at++) {
            if (!breaksBetween(name[at - 1], name[at])) {
                continue;
            }

            const lines = [name.slice(0, at), name.slice(at)];
            const longer = Math.max(...lines.map((line) => widthInEm(line.trimEnd())));

            if (longer <= longest) {
                longest = longer;
                best = lines;
            }
        }

        if (best) {
            return { lines: best, share: Math.ceil((longest / whole) * 100) / 100 };
        }
    }

    return { lines: [name], share: 0.6 };
}
