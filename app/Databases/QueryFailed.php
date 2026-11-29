<?php

namespace App\Databases;

use RuntimeException;

/**
 * The database rejected a typed query. The message is the database's own.
 */
final class QueryFailed extends RuntimeException {}
