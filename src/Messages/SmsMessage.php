<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Messages;

/** A text message. */
final class SmsMessage
{
    /**
     * @param string|null $from Another sender than the one in the configuration.
     */
    public function __construct(
        public private(set) string $text = '',
        public private(set) ?string $from = null,
    ) {}

    public function text(string $text): self
    {
        $this->text = $text;

        return $this;
    }

    public function from(string $from): self
    {
        $this->from = $from;

        return $this;
    }
}
