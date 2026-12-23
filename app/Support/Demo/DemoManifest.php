<?php

namespace App\Support\Demo;

use Illuminate\Support\Facades\File;

/**
 * What `demo:report-data` has created, per school, in a JSON file - so
 * `--fresh` can take away exactly those rows and nothing a person entered.
 *
 * No demo flag column is added to any table: the ids live here instead.
 * Bulk-inserted attendance is remembered as id ranges, everything else by id.
 */
final class DemoManifest
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(private readonly string $path, private readonly int $schoolId)
    {
        if (File::exists($path)) {
            $decoded = json_decode((string) File::get($path), true);
            $this->data = is_array($decoded) ? $decoded : [];
        }
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @return list<mixed> */
    public function get(string $key): array
    {
        $value = $this->data['schools'][(string) $this->schoolId][$key] ?? [];

        return is_array($value) ? array_values($value) : [];
    }

    /** @param  list<mixed>  $values */
    public function add(string $key, array $values): void
    {
        if ($values === []) {
            return;
        }

        $this->data['schools'][(string) $this->schoolId][$key] = array_values(array_merge($this->get($key), $values));
        $this->save();
    }

    public function forget(string $key): void
    {
        unset($this->data['schools'][(string) $this->schoolId][$key]);
        $this->save();
    }

    private function save(): void
    {
        File::ensureDirectoryExists(dirname($this->path));
        $this->data['updated_at'] = now()->toIso8601String();
        File::put($this->path, (string) json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
