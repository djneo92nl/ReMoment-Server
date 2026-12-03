<?php

namespace App\Domain\Device\Settings;

/** One value out of the list the device offers (line-in sensitivity, country, language …). */
final readonly class ChoiceSetting
{
    /** @param list<string> $options */
    public function __construct(public ?string $value, public array $options, public bool $writable = true) {}

    public function accepts(string $value): bool
    {
        return in_array($value, $this->options, true);
    }

    public function toArray(): array
    {
        return ['value' => $this->value, 'options' => $this->options, 'writable' => $this->writable];
    }
}
