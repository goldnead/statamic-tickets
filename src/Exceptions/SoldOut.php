<?php

namespace Goldnead\Tickets\Exceptions;

use RuntimeException;

/** Not enough seats left. Internal; buyers see {@see OrderRefused}. */
class SoldOut extends RuntimeException {}
