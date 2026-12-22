import { ref } from 'vue';

/**
 * Whether the last click came to nothing: there is no connection, or something in front of the site answered in its
 * place. Set in app.ts, which hears of it from Inertia, and shown by FlashMessage.
 */
export const trouble = ref(false);
