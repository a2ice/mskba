<?php

namespace App\Modules\Location\Application\Services;

final class AddressDisplayFormatter
{
    public function forVenue(?\App\Modules\Venue\Domain\Models\Venue $venue): ?string
    {
        $address = $venue?->location?->address;

        return $this->format(
            $address?->full_address ?: $venue?->raw_address,
            $address?->city,
            $address?->street,
            $address?->building,
        );
    }

    public function format(
        ?string $rawAddress,
        ?string $city = null,
        ?string $street = null,
        ?string $building = null,
    ): ?string {
        $parts = array_values(array_filter(array_map('trim', explode(',', (string) $rawAddress)), 'strlen'));
        $parts = array_values(array_filter($parts, static fn (string $part): bool =>
            ! preg_match('/^(?:\d{6}|Россия|Российская Федерация|РФ|Russia)$/iu', $part)
        ));
        if ($parts) {
            $parts[0] = preg_replace('/^\d{6}\s+/u', '', $parts[0]);
        }
        $city = trim((string) $city);
        $street = trim((string) $street);
        $building = trim((string) $building);
        if ($city !== '' && $street !== '' && ($building !== '' || ! $parts)) {
            return implode(', ', array_filter([$city, $street, $building], 'strlen'));
        }
        // Keep the house and unit from free text when directory fields are incomplete.
        foreach ($parts as $index => $part) {
            $name = preg_replace('/^(?:г\.?\s+|город\s+)/iu', '', $part);
            if (($city !== '' && mb_strtolower($name) === mb_strtolower($city))
                || ($city === '' && ($name !== $part || preg_match('/^(Москва|Санкт-Петербург|Севастополь)$/iu', $name)))) {
                $parts = array_slice($parts, $index + 1);
                $city = $name;
                break;
            }
        }
        while (count($parts) > 1 && preg_match('/(?: область| край| округ| район|^Республика .+)$/iu', $parts[0])) {
            array_shift($parts);
        }
        if (! $parts) {
            $parts = array_filter([$street, $building], 'strlen');
        }
        if ($city !== '') {
            array_unshift($parts, $city);
        }

        return $parts ? implode(', ', $parts) : null;
    }
}
