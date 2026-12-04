<?php

namespace App\Dns;

use RuntimeException;

/** Cloudflare refused a request, or could not be reached. The message is for people. */
class CloudflareException extends RuntimeException {}
