interface Draft {
    kind: string;
    text: string;
}

const PLACE = 'feedback-draft';

/**
 * What somebody writes on the feedback page stays in this tab until it is sent: they may be in the game for hours in
 * between, and signed out when they come back. A browser may refuse to keep anything. Then the form is empty.
 */
export function readDraft(): Draft | null {
    try {
        const draft = JSON.parse(sessionStorage.getItem(PLACE) ?? 'null') as Draft | null;

        return draft?.text ? draft : null;
    } catch {
        return null;
    }
}

export function keepDraft(draft: Draft): void {
    try {
        if (draft.text.trim() === '') {
            sessionStorage.removeItem(PLACE);
        } else {
            sessionStorage.setItem(PLACE, JSON.stringify(draft));
        }
    } catch {
        // As above.
    }
}

/** For whoever signs out or deletes their account: the next person at this computer must not find it. */
export function forgetDraft(): void {
    keepDraft({ kind: '', text: '' });
}
