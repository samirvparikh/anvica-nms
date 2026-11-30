<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Single-row settings for the SLA business-hours window (default 10:00 – 19:00).
 */
class SlaSetting extends Model
{
    /** Count only the part of the outage that overlaps business hours. */
    public const TREAT_IN_WINDOW_ONLY = 'in_window_only';

    /** Count the full outage duration, including time outside business hours. */
    public const TREAT_COUNT = 'count';

    /** Do not count the outage at all. */
    public const TREAT_EXCLUDE = 'exclude';

    protected $fillable = [
        'business_start_time',
        'business_end_time',
        'working_days',
        'holidays',
        'timezone',
        'pending_treatment',
        'availability_target',
    ];

    protected function casts(): array
    {
        return [
            'working_days' => 'array',
            'holidays' => 'array',
            'availability_target' => 'float',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function treatmentLabels(): array
    {
        return [
            self::TREAT_IN_WINDOW_ONLY => 'Count in-window part only',
            self::TREAT_COUNT => 'Count full outage',
            self::TREAT_EXCLUDE => 'Exclude from SLA',
        ];
    }

    /**
     * @return array<int, string> ISO day number (1 = Mon … 7 = Sun) => label
     */
    public static function dayLabels(): array
    {
        return [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
    }

    public static function instance(): self
    {
        if (! Schema::hasTable('sla_settings')) {
            return static::defaults();
        }

        return static::query()->first() ?? static::query()->create(static::defaultValues());
    }

    public static function defaults(): self
    {
        return new static(static::defaultValues());
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultValues(): array
    {
        return [
            'business_start_time' => '10:00',
            'business_end_time' => '19:00',
            'working_days' => [1, 2, 3, 4, 5, 6],
            'holidays' => [],
            'timezone' => config('app.timezone'),
            'pending_treatment' => self::TREAT_IN_WINDOW_ONLY,
            'availability_target' => 99.5,
        ];
    }

    /**
     * @return list<int>
     */
    public function workingDays(): array
    {
        $days = array_filter(
            array_map('intval', (array) ($this->working_days ?? [])),
            fn (int $d) => $d >= 1 && $d <= 7,
        );

        return $days === [] ? [1, 2, 3, 4, 5, 6] : array_values(array_unique($days));
    }

    /**
     * @return list<string> Y-m-d
     */
    public function holidayDates(): array
    {
        return array_values(array_filter(array_map('trim', (array) ($this->holidays ?? []))));
    }

    public function tz(): string
    {
        return $this->timezone ?: (string) config('app.timezone', 'UTC');
    }

    public function windowLabel(): string
    {
        return $this->business_start_time.' – '.$this->business_end_time;
    }
}
