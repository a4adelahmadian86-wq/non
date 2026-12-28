<?php

namespace App\Exceptions;

use RuntimeException;

/** A delivery check failed with a message that can be shown to the buyer. */
final class StoreDeliveryUnavailable extends RuntimeException {}
