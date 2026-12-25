<?php

use App\Modules\Settings\Services\SettingsService;
use Carbon\Carbon;

if (! function_exists('setting')) {
    /**
     * Get a setting value
     */
    function setting(string $key, mixed $default = null): mixed
    {
        return app(SettingsService::class)->get($key, $default);
    }
}

if (! function_exists('format_date')) {
    /**
     * Format a date using the system date_format setting.
     *
     * @param  bool  $withTime  Append time (h:i A) after the date format
     */
    function format_date(DateTimeInterface|string|null $date, bool $withTime = false): string
    {
        if (! $date) {
            return '';
        }

        if (is_string($date)) {
            $date = Carbon::parse($date);
        }

        $format = setting('date_format', 'd M, Y');

        if ($withTime) {
            $format .= ' \a\t h:i A';
        }

        return Carbon::instance($date)->timezone(display_timezone())->format($format);
    }
}

if (! function_exists('display_timezone')) {
    /**
     * The signed-in person's timezone. Times are stored in UTC and shown in this one.
     */
    function display_timezone(): string
    {
        return (string) config('app.display_timezone', config('app.timezone'));
    }
}

if (! function_exists('utc_date')) {
    /**
     * Reads a date typed in the signed-in person's timezone as UTC. A date that names its own
     * timezone keeps it; anything unreadable is returned as it is, for validation to refuse.
     */
    function utc_date(mixed $date): mixed
    {
        if (! is_string($date) || blank($date)) {
            return $date;
        }

        return rescue(fn (): string => Carbon::parse($date, display_timezone())->utc()->toDateTimeString(), $date, report: false);
    }
}
