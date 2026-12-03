<?php

namespace App\Sites;

use RuntimeException;

/**
 * GitHub did not let a deploy key read the repository, or could not be asked.
 */
final class DeployKeyRefused extends RuntimeException {}
