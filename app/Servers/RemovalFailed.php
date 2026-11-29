<?php

namespace App\Servers;

use RuntimeException;

/**
 * The server could not remove a file or run a clean-up. The message is what it printed.
 */
final class RemovalFailed extends RuntimeException {}
