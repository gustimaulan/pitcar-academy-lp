<?php

namespace App\Services\WhatsAppAi;

use RuntimeException;

/** kirimdev could not take the message right now (outage, rate limit); trying again is safe. */
class SendFailedTemporarily extends RuntimeException {}
