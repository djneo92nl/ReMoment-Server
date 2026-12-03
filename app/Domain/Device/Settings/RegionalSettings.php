<?php

namespace App\Domain\Device\Settings;

/** Country, language and clock of a device. Time zone and daylight saving are read-only on the devices seen so far. */
final readonly class RegionalSettings
{
    public function __construct(
        public ChoiceSetting $country,
        public ChoiceSetting $language,
        public ChoiceSetting $region,
        public ChoiceSetting $dateTimeMode,
        public ?string $timeZone,
        public ?string $timeZoneOffset,
        public ?string $daylightSaving,
        public ?bool $inDaylightSaving,
        public ?string $dateTime,
    ) {}

    public function toArray(): array
    {
        return [
            'country' => $this->country->toArray(),
            'language' => $this->language->toArray(),
            'region' => $this->region->toArray(),
            'date_time_mode' => $this->dateTimeMode->toArray(),
            'time_zone' => $this->timeZone,
            'time_zone_offset' => $this->timeZoneOffset,
            'daylight_saving' => $this->daylightSaving,
            'in_daylight_saving' => $this->inDaylightSaving,
            'date_time' => $this->dateTime,
        ];
    }
}
