<?php

namespace App\Dns;

use RuntimeException;

/** A DNS provider refused a request, or could not be reached. The message is for people. */
class DnsProviderException extends RuntimeException {}
