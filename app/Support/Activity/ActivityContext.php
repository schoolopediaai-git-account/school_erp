<?php

namespace App\Support\Activity;

use Illuminate\Http\Request;

/**
 * Which screen the current action came from (M01-21).
 *
 * This exists because of one awkward fact: **Livewire posts every action in the
 * application to the same URL.** `/livewire/update` is true of a fee being
 * collected, a student being deleted and a filter being changed, so a log that
 * records the route records nothing worth reading.
 *
 * So the page is resolved from the Livewire payload instead - the component
 * that was mounted and the method that was called - and only falls back to the
 * route name for a plain form post. The result is a log row that says
 * "Fees · Collect · recordPayment" rather than "POST /livewire/update".
 *
 * A console command or a queued job has no request at all; everything here
 * then answers null, and the log row simply has no page, which is itself the
 * honest answer.
 */
class ActivityContext
{
    /** Set by a screen that knows better than this class does. */
    private ?string $override = null;

    /** The parsed Livewire payload, read once per request. */
    private ?array $payload = null;

    public function __construct(private readonly Request $request) {}

    /**
     * Name the screen by hand, for a job or a command that is standing in for
     * one - the rollover, a nightly fine run.
     */
    public function on(?string $page): void
    {
        $this->override = $page;
    }

    /** The screen, as a person would name it. */
    public function page(): ?string
    {
        if ($this->override !== null) {
            return $this->override;
        }

        if (! $this->hasRequest()) {
            return app()->runningInConsole() ? 'console' : null;
        }

        return $this->livewireComponent() ?? $this->request->route()?->getName();
    }

    /** The method called, when the action came from a Livewire component. */
    public function method(): ?string
    {
        if (! $this->hasRequest()) {
            return null;
        }

        return $this->livewireCall() ?? $this->request->method();
    }

    /**
     * The address the person was actually looking at.
     *
     * For Livewire that is not the request URL - it is the page the component
     * is mounted on, which Livewire sends along in the snapshot.
     */
    public function url(): ?string
    {
        if (! $this->hasRequest()) {
            return null;
        }

        $path = data_get($this->snapshot(), 'memo.path');

        return $path !== null
            ? url($path)
            : $this->request->fullUrl();
    }

    public function ip(): ?string
    {
        return $this->hasRequest() ? $this->request->ip() : null;
    }

    public function userAgent(): ?string
    {
        return $this->hasRequest() ? substr((string) $this->request->userAgent(), 0, 255) : null;
    }

    // -------------------------------------------------------------- internal

    private function hasRequest(): bool
    {
        return ! app()->runningInConsole();
    }

    /** "Fees · Fee setup" from `App\Livewire\Fees\FeeSetup`. */
    private function livewireComponent(): ?string
    {
        $name = data_get($this->snapshot(), 'memo.name');

        if (! is_string($name) || $name === '') {
            return null;
        }

        // Livewire names are kebab, dot-separated: "fees.fee-setup".
        return collect(explode('.', $name))
            ->map(fn (string $part) => ucfirst(str_replace('-', ' ', $part)))
            ->implode(' · ');
    }

    /**
     * The mounted component's snapshot. Livewire 3 sends it as a JSON
     * string, not an object - read as an array it was never found, and every
     * row said "default.livewire.update" instead of the screen.
     *
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        $snapshot = data_get($this->livewirePayload(), 'components.0.snapshot');

        if (is_string($snapshot)) {
            $snapshot = json_decode($snapshot, true);
        }

        return is_array($snapshot) ? $snapshot : [];
    }

    private function livewireCall(): ?string
    {
        $method = data_get($this->livewirePayload(), 'components.0.calls.0.method');

        return is_string($method) && $method !== '' ? $method : null;
    }

    /**
     * The Livewire payload, parsed once.
     *
     * An instance property, not a static: a queue worker keeps the process
     * alive across jobs, and a cache that outlives the request would hand one
     * person's screen to the next person's log row.
     *
     * @return array<string, mixed>
     */
    private function livewirePayload(): array
    {
        if ($this->payload !== null) {
            return $this->payload;
        }

        if (! $this->hasRequest() || ! $this->request->hasHeader('X-Livewire')) {
            return $this->payload = [];
        }

        $payload = $this->request->json()->all();

        return $this->payload = is_array($payload) ? $payload : [];
    }
}
