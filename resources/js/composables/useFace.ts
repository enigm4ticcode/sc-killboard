import type { Pilot } from '@/types/models';

/** What RSI itself shows for a pilot without a picture. The site's own copy: nothing is loaded from RSI. */
const NO_PICTURE = '/images/pilot-without-picture.webp';

/** The picture of a pilot. One whom nobody knows yet (null) looks like one without a picture. */
export const faceOf = (pilot: Pilot | null): string => pilot?.avatar ?? NO_PICTURE;
