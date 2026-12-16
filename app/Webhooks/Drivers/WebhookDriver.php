<?php

namespace App\Webhooks\Drivers;

use App\Webhooks\PurchaseEvent;

interface WebhookDriver
{
    /** Traduz o corpo recebido da plataforma para um evento de compra. */
    public function toPurchaseEvent(array $payload): PurchaseEvent;
}
