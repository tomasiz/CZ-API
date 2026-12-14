<?php

declare(strict_types=1);

namespace Casamiza\Domain\Webhook;

/** Pourquoi un message de webhook n'a pas été pris en compte. La valeur est le code retenu en base et dans les journaux (traduit par le front). */
enum WebhookRejection: string
{
    case MissingHeaders = 'missing_headers';
    case InvalidSignature = 'invalid_signature';
    case TimestampOutOfRange = 'timestamp_out_of_range';
    case InvalidPayload = 'invalid_payload';
    case ProcessingFailed = 'processing_failed';
}
