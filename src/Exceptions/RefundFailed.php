<?php

namespace Goldnead\Tickets\Exceptions;

use RuntimeException;

/** The money did not go back, or nobody knows yet. The message is for the Control Panel. */
class RefundFailed extends RuntimeException {}
