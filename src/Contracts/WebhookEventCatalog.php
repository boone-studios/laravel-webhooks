<?php

namespace BooneStudios\Webhooks\Contracts;

interface WebhookEventCatalog
{
    public function isImplemented(string $event): bool;
}
