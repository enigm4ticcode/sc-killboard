<?php

namespace App\Services\Rsi;

use RuntimeException;

/**
 * RSI did not answer, or with something that is not a profile page. This says nothing about the pilot, so
 * whoever catches it must leave stored data alone.
 */
final class RsiUnreachable extends RuntimeException {}
