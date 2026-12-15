<?php

declare(strict_types=1);

namespace Shipeasy\Events;

use Shipeasy\Engine;
use Shipeasy\Logger;
use Shipeasy\Module;
use Shipeasy\Modules;

/**
 * The events module: `track()` — conversion / custom metric events, sent over
 * the shared `/collect` transport. Fetches nothing.
 *
 * ```php
 * Shipeasy\configure($key, null, ['modules' => [Shipeasy\Events\EventsModule::class]]);
 * (new Shipeasy\Client($user))->track('checkout_completed', ['amount' => 42]);
 * ```
 */
final class EventsModule implements Module
{
    public static function moduleName(): string
    {
        return Modules::EVENTS;
    }

    public function __construct(private readonly Engine $engine)
    {
    }

    /** @param array<string, mixed> $properties */
    public function track(string $userId, string $eventName, array $properties = []): void
    {
        try {
            if ($this->engine->isLocalOnly()) return; // test/offline never sends events
            $safeProps = $this->engine->stripPrivate($properties);
            $event = [
                'type' => 'metric',
                'event_name' => $eventName,
                'user_id' => $userId,
                'ts' => (int) (microtime(true) * 1000),
            ];
            if (!empty($safeProps)) $event['properties'] = $safeProps;
            $this->engine->collect($event);
        } catch (\Throwable $e) {
            // Fire-and-forget: a tracking failure must never break the caller.
            Logger::warn("track('$eventName'): event dropped — " . $e->getMessage());
        }
    }
}
