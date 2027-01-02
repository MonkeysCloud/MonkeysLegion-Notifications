<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Messages;

/** A message for phones and other devices. FCM and APNs both take it. */
final class PushMessage
{
    /** @var array<string, string> */
    public private(set) array $data = [];
    public private(set) ?int $badge = null;
    public private(set) ?string $sound = null;
    public private(set) ?string $image = null;
    public private(set) ?int $ttl = null;
    public private(set) ?string $collapseKey = null;
    public private(set) bool $highPriority = true;

    public function __construct(
        public private(set) string $title = '',
        public private(set) string $body = '',
    ) {}

    public function title(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function body(string $body): self
    {
        $this->body = $body;

        return $this;
    }

    /**
     * Extra values for the app. The services only carry text, so other values become text.
     *
     * @param array<string, scalar|null> $data
     */
    public function data(array $data): self
    {
        foreach ($data as $key => $value) {
            $this->data[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        return $this;
    }

    /** The number on the app icon. 0 removes it. */
    public function badge(int $badge): self
    {
        $this->badge = max(0, $badge);

        return $this;
    }

    public function sound(string $sound = 'default'): self
    {
        $this->sound = $sound;

        return $this;
    }

    /** With APNs, the app needs a notification service extension that loads the address in "image". */
    public function image(string $url): self
    {
        $this->image = $url;

        return $this;
    }

    /** How many seconds the service keeps trying a device that is offline. 0 means one try. */
    public function ttl(int $seconds): self
    {
        $this->ttl = max(0, $seconds);

        return $this;
    }

    /** A newer message with the same key replaces the older one. */
    public function collapseKey(string $key): self
    {
        $this->collapseKey = $key;

        return $this;
    }

    /** Let the device wait for a good moment, to save its battery. */
    public function lowPriority(): self
    {
        $this->highPriority = false;

        return $this;
    }
}
