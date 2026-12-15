<?php

namespace RSE\Delivra\Digest;

use RSE\Delivra\Digest\Messages\DigestMessage;
use RSE\Delivra\Digest\Models\DigestItem;
use RSE\Delivra\Exceptions\InApp\InvalidPayloadException;
use RSE\Delivra\InApp\InAppManager;
use RSE\Delivra\InApp\InAppRenderer;
use RSE\Delivra\InApp\Values\RenderContext;

/**
 * A waiting line to the array the email shows. Text and links follow the bell's rules.
 */
class DigestRenderer extends InAppRenderer
{
    public function renderLine(DigestItem $item, ?string $locale = null, ?string $timezone = null): array
    {
        $payload = $item->payload ?? [];

        if (($payload['v'] ?? null) !== DigestMessage::VERSION) {
            throw new InvalidPayloadException("Digest line [{$item->getKey()}] has an unknown payload version.");
        }

        $context = new RenderContext(
            $locale ?? app()->getLocale(),
            $timezone ?? InAppManager::resolveTimezone(InAppManager::hasTimezoneResolver() ? $item->notifiable : null),
        );

        return [
            'title'      => $this->text($payload['title'] ?? null, $context),
            'body'       => $this->text($payload['body'] ?? null, $context),
            'url'        => $this->url($payload['link'] ?? null),
            'data'       => (array) ($payload['data'] ?? []),
            'category'   => $item->category,
            'created_at' => $item->created_at->copy()->setTimezone($context->timezone)->locale($context->locale),
        ];
    }
}
