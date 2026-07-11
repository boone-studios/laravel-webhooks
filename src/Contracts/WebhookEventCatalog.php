<?php

namespace BooneStudios\Webhooks\Contracts;

interface WebhookEventCatalog
{
    /**
     * Determine whether the host application has implemented the given webhook event.
     *
     * @param  string  $event  The event name to check.
     * @return bool
     */
    public function isImplemented(string $event): bool;
}
