<?php

namespace App\Services;

use App\Models\WebhookEvent;
use App\Webhooks\Drivers\TutoryDriver;

/**
 * Webhook legado da Tutory (/webhooks/tutory). A regra de matrícula fica no PurchaseWebhookProcessor.
 */
class TutoryWebhookProcessor
{
    public function __construct(
        protected PurchaseWebhookProcessor $processor,
        protected TutoryDriver $driver,
    ) {}

    public function process(array $payload): WebhookEvent
    {
        return $this->processor->process('tutory', $payload, $this->driver->toPurchaseEvent($payload));
    }

    public function isApproved(array $payload): bool
    {
        return $this->driver->isApproved($payload);
    }
}
