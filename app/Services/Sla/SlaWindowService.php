<?php

namespace App\Services\Sla;

use App\Models\SlaSetting;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Pure business-hours arithmetic for the SLA window (default Mon–Sat 10:00 – 19:00).
 *
 * All intervals are handled as [startTimestamp, endTimestamp] integer pairs so the
 * maths is independent of the timezone the Carbon instances happen to carry.
 */
class SlaWindowService
{
    /** Safety cap so a corrupt event (e.g. down_at in 1970) cannot loop forever. */
    protected const MAX_DAYS = 800;

    public function __construct(
        protected ?SlaSetting $settings = null,
    ) {}

    public function settings(): SlaSetting
    {
        return $this->settings ??= SlaSetting::instance();
    }

    public function withSettings(SlaSetting $settings): static
    {
        $clone = clone $this;
        $clone->settings = $settings;

        return $clone;
    }

    /**
     * Business-window intervals that intersect [$start, $end].
     *
     * @return list<array{0: int, 1: int}>
     */
    public function windowsBetween(CarbonInterface $start, CarbonInterface $end): array
    {
        $from = $start->getTimestamp();
        $to = $end->getTimestamp();

        if ($to <= $from) {
            return [];
        }

        $settings = $this->settings();
        $tz = $settings->tz();
        $workingDays = $settings->workingDays();
        $holidays = array_flip($settings->holidayDates());
        [$startH, $startM] = $this->parseTime($settings->business_start_time, 10, 0);
        [$endH, $endM] = $this->parseTime($settings->business_end_time, 19, 0);
        $overnight = ($endH * 60 + $endM) <= ($startH * 60 + $startM);

        // Start one day early so an overnight window that began yesterday is included.
        $day = Carbon::createFromTimestamp($from, $tz)->startOfDay()->subDay();
        $lastDay = Carbon::createFromTimestamp($to, $tz)->startOfDay();
        $windows = [];
        $guard = 0;

        while ($day->lte($lastDay) && $guard++ < self::MAX_DAYS) {
            if (in_array($day->isoWeekday(), $workingDays, true) && ! isset($holidays[$day->format('Y-m-d')])) {
                $winStart = $day->copy()->setTime($startH, $startM)->getTimestamp();
                $winEnd = ($overnight ? $day->copy()->addDay() : $day->copy())->setTime($endH, $endM)->getTimestamp();

                $s = max($from, $winStart);
                $e = min($to, $winEnd);

                if ($e > $s) {
                    $windows[] = [$s, $e];
                }
            }

            $day->addDay();
        }

        return $windows;
    }

    /**
     * Seconds of [$start, $end] that fall inside the business window,
     * minus any $exclusions (e.g. approved maintenance windows).
     *
     * @param  list<array{0: int, 1: int}>  $exclusions
     */
    public function businessSecondsBetween(CarbonInterface $start, CarbonInterface $end, array $exclusions = []): int
    {
        return self::sumIntervals(self::subtractIntervals($this->windowsBetween($start, $end), $exclusions));
    }

    /**
     * Seconds of [$start, $end] minus $exclusions, ignoring business hours.
     *
     * @param  list<array{0: int, 1: int}>  $exclusions
     */
    public function wallSecondsBetween(CarbonInterface $start, CarbonInterface $end, array $exclusions = []): int
    {
        $from = $start->getTimestamp();
        $to = $end->getTimestamp();

        if ($to <= $from) {
            return 0;
        }

        return self::sumIntervals(self::subtractIntervals([[$from, $to]], $exclusions));
    }

    public function isInsideWindow(CarbonInterface $moment): bool
    {
        return $this->businessSecondsBetween($moment, $moment->copy()->addSecond()) > 0;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $intervals
     */
    public static function sumIntervals(array $intervals): int
    {
        return (int) array_sum(array_map(fn (array $i) => max(0, $i[1] - $i[0]), $intervals));
    }

    /**
     * Remove every $exclusion range from every $interval.
     *
     * @param  list<array{0: int, 1: int}>  $intervals
     * @param  list<array{0: int, 1: int}>  $exclusions
     * @return list<array{0: int, 1: int}>
     */
    public static function subtractIntervals(array $intervals, array $exclusions): array
    {
        if ($exclusions === []) {
            return $intervals;
        }

        foreach ($exclusions as [$exStart, $exEnd]) {
            if ($exEnd <= $exStart) {
                continue;
            }

            $next = [];

            foreach ($intervals as [$s, $e]) {
                if ($exEnd <= $s || $exStart >= $e) {
                    $next[] = [$s, $e];

                    continue;
                }

                if ($exStart > $s) {
                    $next[] = [$s, $exStart];
                }

                if ($exEnd < $e) {
                    $next[] = [$exEnd, $e];
                }
            }

            $intervals = $next;
        }

        return $intervals;
    }

    /**
     * @return array{0: int, 1: int}
     */
    protected function parseTime(?string $value, int $defaultHour, int $defaultMinute): array
    {
        if (! $value || ! preg_match('/^(\d{1,2}):(\d{2})/', $value, $m)) {
            return [$defaultHour, $defaultMinute];
        }

        return [min(23, (int) $m[1]), min(59, (int) $m[2])];
    }
}
