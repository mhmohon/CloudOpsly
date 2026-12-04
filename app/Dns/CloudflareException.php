<?php

namespace App\Dns;

/** Cloudflare refused a request, or could not be reached. The message is for people. */
class CloudflareException extends DnsProviderException {}
