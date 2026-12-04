<?php

namespace App\Presentation\Http;

use Illuminate\Support\Arr;

/** Applied, server-resolved filter labels and ordinary GET removal links. */
final class CatalogFilterChips
{
    private array $chips = [];
    private array $query;

    public function __construct(private readonly string $baseUrl, array $query)
    {
        $this->query = Arr::except($query, ['page', 'fragment']);
    }

    public function url(?array $query = null): string
    {
        $encoded = http_build_query($query ?? $this->query, '', '&', PHP_QUERY_RFC3986);

        return $this->baseUrl.($encoded === '' ? '' : '?'.$encoded);
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->query);
    }

    public function all(): array
    {
        return $this->chips;
    }

    public function one(string $name, mixed $value, ?string $label, array $also = []): self
    {
        if ($this->has($name) && $value !== null && $value !== '' && $value !== false && filled($label)) {
            $this->add($name, $label, array_map(fn ($key) => ['name' => $key], [$name, ...$also]));
        }

        return $this;
    }

    public function text(string $name, mixed $value, string $prefix = ''): self
    {
        return $this->one($name, $value, is_scalar($value) ? $prefix.trim((string) $value) : null);
    }

    public function flag(string $name, mixed $value, string $label, array $also = []): self
    {
        return $this->one($name, (bool) $value, $label, $also);
    }

    public function each(string $name, mixed $value, iterable $options, callable $id, callable $label, ?callable $color = null): self
    {
        if (! $this->has($name)) {
            return $this;
        }
        $selected = array_map('strval', (array) $value);
        foreach ($options as $option) {
            $key = (string) $id($option);
            if (in_array($key, $selected, true)) {
                $this->add($name.':'.$key, $label($option), [['name' => $name, 'value' => $key]], $color ? $color($option) : null);
            }
        }

        return $this;
    }

    public function choice(string $name, mixed $value, iterable $options, callable $id, callable $label): self
    {
        if (! is_scalar($value) || $value === '') {
            return $this;
        }
        foreach ($options as $option) {
            if ((string) $id($option) === (string) $value) {
                return $this->one($name, $value, $label($option));
            }
        }

        return $this;
    }

    public function group(string $key, ?string $label, array $names): self
    {
        if (filled($label) && collect($names)->contains(fn ($name) => $this->has($name))) {
            $this->add($key, $label, array_map(fn ($name) => ['name' => $name], $names));
        }

        return $this;
    }

    private function add(string $key, string $label, array $remove, ?string $color = null): void
    {
        $query = $this->query;
        foreach ($remove as $operation) {
            $name = $operation['name'];
            if (isset($operation['value']) && is_array($query[$name] ?? null)) {
                $remaining = array_values(array_filter($query[$name], fn ($value) => (string) $value !== $operation['value']));
                if ($remaining !== []) {
                    $query[$name] = $remaining;

                    continue;
                }
            }
            unset($query[$name]);
        }
        $this->chips[] = [
            'key' => $key, 'label' => $label, 'color' => $color,
            'remove' => $remove, 'removeUrl' => $this->url($query),
        ];
    }
}
