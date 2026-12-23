<?php

namespace App\Services\Discord;

use RuntimeException;

/**
 * The webhook does not exist any more: somebody deleted it, its channel or the whole server. It never comes back, and
 * Discord shuts out who keeps asking for one that is gone.
 */
class WebhookGone extends RuntimeException {}
