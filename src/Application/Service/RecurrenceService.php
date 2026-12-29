<?php

declare(strict_types=1);

namespace WebCalendar\Core\Application\Service;

use WebCalendar\Core\Domain\Entity\Event;
use WebCalendar\Core\Domain\ValueObject\DateRange;
use Icalendar\Component\VEvent;
use Icalendar\Recurrence\RecurrenceExpander;
use Icalendar\Recurrence\Occurrence;
use Icalendar\Recurrence\RRule;

/**
 * Service for expanding repeating events into concrete occurrences.
 */
final class RecurrenceService
{
    private readonly RecurrenceExpander $expander;

    public function __construct()
    {
        $this->expander = new RecurrenceExpander();
    }

    /**
     * Expands a repeating event into occurrences within the given date range.
     *
     * @return Occurrence[]
     */
    public function expand(Event $event, DateRange $range): array
    {
        if (!$event->recurrence()->isRepeating()) {
            return [
                new Occurrence($event->start(), $event->end())
            ];
        }

        $vevent = new VEvent();
        $vevent->setDtStart($this->generationStart($event, $range)->format('Ymd\THis'));
        $vevent->setDuration('PT' . $event->duration() . 'M');
        $vevent->setUid($event->uid());

        $recurrence = $event->recurrence();
        if ($recurrence->rule() !== null) {
            $vevent->setRrule($recurrence->rule()->toString());
        }

        // EXDATEs and RDATEs are stored by day (cal_date is YYYYMMDD), and
        // the repository rebuilds them with whatever clock time the request
        // ran at. Pin each one to the series' start time, or an EXDATE never
        // matches the occurrence it was written to remove.
        $startTime = $event->start()->format('His');

        foreach ($recurrence->exDate()->dates() as $date) {
            $vevent->addExdate($date->format('Ymd') . 'T' . $startTime);
        }

        foreach ($recurrence->rDate()->dates() as $date) {
            $vevent->addRdate($date->format('Ymd') . 'T' . $startTime);
        }

        $occurrences = [];
        // The expander needs an end date for unbounded rules
        $expansionEnd = $range->endDate();
        
        foreach ($this->expander->expand($vevent, $expansionEnd) as $occurrence) {
            if ($occurrence->getStart() > $range->endDate()) {
                break;
            }
            
            if ($occurrence->getStart() >= $range->startDate()) {
                $occurrences[] = $occurrence;
            }
        }

        return $occurrences;
    }

    /**
     * Most candidate dates a COUNT series may walk to reach a range. About
     * 54 years of a daily series; one just under the limit costs roughly
     * 0.4 s and 7 MB per view.
     */
    private const MAX_COUNTED_CANDIDATES = 20000;

    /**
     * Where generation starts: the series' DTSTART, moved forward by whole
     * periods to just before the range when that cannot change which
     * occurrences fall inside it.
     *
     * The expander walks from DTSTART to the range end, so without this the
     * cost of every view grows with the series' age: one public series
     * dated centuries back costs seconds and over 100 MB on every month
     * anyone looks at.
     *
     * Rules without COUNT are moved. DAILY and WEEKLY repeat exactly every
     * INTERVAL days or weeks (the generator ignores BYSETPOS there), and
     * MONTHLY and YEARLY build each month or year on its own. A COUNT rule
     * counts from DTSTART, so it cannot be moved; instead it is refused when
     * reaching the range would walk too many dates.
     *
     * @throws \DomainException for a COUNT series too long to expand here
     */
    private function generationStart(Event $event, DateRange $range): \DateTimeImmutable
    {
        $start = $event->start();
        $rule = $event->recurrence()->rule()?->getRRule();
        if ($rule === null || $range->startDate() <= $start) {
            return $start;
        }
        if ($rule->hasCount()) {
            $this->assertCountedWalkIsBounded($rule, $start, $range->endDate());
            return $start;
        }

        $interval = max(1, $rule->getInterval());
        $gap = $start->diff($range->startDate());

        if (in_array($rule->getFreq(), ['DAILY', 'WEEKLY'], true)) {
            // Stay a full period short of the range, so a WEEKLY;BYDAY week
            // that straddles the new start lies wholly before the range.
            $periodDays = $rule->getFreq() === 'DAILY' ? $interval : 7 * $interval;
            $periods = intdiv((int) $gap->days, $periodDays) - 1;

            return $periods < 1 ? $start : $start->modify('+' . ($periods * $periodDays) . ' days');
        }

        if (!in_array($rule->getFreq(), ['MONTHLY', 'YEARLY'], true)) {
            return $start;
        }

        $periodMonths = $rule->getFreq() === 'MONTHLY' ? $interval : 12 * $interval;
        $periods = intdiv(12 * $gap->y + $gap->m, $periodMonths) - 1;
        if ($periods < 1) {
            return $start;
        }
        if ((int) $start->format('j') > 28) {
            if ($this->usesStartDay($rule)) {
                // At most twelve dates a year, and moving could change the
                // day the generator derives from DTSTART.
                return $start;
            }
            $start = $start->modify('first day of this month');
        }

        return $start->modify('+' . ($periods * $periodMonths) . ' months');
    }

    /** Whether a MONTHLY or YEARLY rule takes its day of month from DTSTART. */
    private function usesStartDay(RRule $rule): bool
    {
        if ($rule->getByDay() !== [] || $rule->getByMonthDay() !== [] || $rule->getBySetPos() !== []) {
            return false;
        }

        return $rule->getFreq() === 'MONTHLY'
            || ($rule->getByWeekNo() === [] && $rule->getByYearDay() === []);
    }

    /**
     * @throws \DomainException when the generator would walk more than
     *         MAX_COUNTED_CANDIDATES dates from DTSTART to the range end
     */
    private function assertCountedWalkIsBounded(
        RRule $rule,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end
    ): void {
        $days = (int) $start->diff($end)->days + 1;
        $interval = max(1, $rule->getInterval());
        $perPeriod = $this->candidatesPerPeriod($rule);
        $periods = match ($rule->getFreq()) {
            'DAILY' => intdiv($days, $interval) + 1,
            'WEEKLY' => intdiv($days, 7 * $interval) + 1,
            'MONTHLY' => intdiv($days, 28 * $interval) + 1,
            'YEARLY' => intdiv($days, 365 * $interval) + 1,
            default => $days,
        };
        $candidates = $perPeriod * $periods;

        // The walk also ends once COUNT dates are found. Where every period
        // is sure to yield some, that bounds it however old the series is,
        // so a short finished series is never refused.
        $hits = $this->guaranteedHitsPerPeriod($rule, $start);
        if ($hits > 0) {
            $needed = intdiv((int) $rule->getCount() + $hits - 1, $hits);
            $candidates = min($candidates, $perPeriod * $needed);
        }

        if ($candidates > self::MAX_COUNTED_CANDIDATES) {
            throw new \DomainException('Counted series is too long to expand for this range.');
        }
    }

    /** Dates the generator checks in each DAILY day, week, month or year. */
    private function candidatesPerPeriod(RRule $rule): int
    {
        $expands = $rule->getByDay() !== [] || $rule->getByMonthDay() !== []
            || $rule->getBySetPos() !== [] || $rule->getByWeekNo() !== []
            || $rule->getByYearDay() !== [];

        return match ($rule->getFreq()) {
            'DAILY' => 1,
            'WEEKLY' => 7,
            'MONTHLY' => $expands ? 31 : 1,
            'YEARLY' => ($expands ? 31 : 1) * max(1, count($rule->getByMonth())),
            default => 1,
        };
    }

    /**
     * The fewest occurrences every period is certain to yield, or 0 when
     * the rule can leave a period empty (or is too involved to tell).
     */
    private function guaranteedHitsPerPeriod(RRule $rule, \DateTimeImmutable $start): int
    {
        if ($rule->getByWeekNo() !== [] || $rule->getByYearDay() !== []) {
            return 0;
        }
        $freq = $rule->getFreq();
        // BYSETPOS only applies to MONTHLY and YEARLY sets.
        if ($rule->getBySetPos() !== [] && in_array($freq, ['MONTHLY', 'YEARLY'], true)) {
            return 0;
        }
        if ($rule->getByMonth() !== [] && $freq !== 'YEARLY') {
            return 0;
        }

        $days = [];
        foreach ($rule->getByDay() as $byDay) {
            $days[$byDay['day'] . ':' . ($byDay['ordinal'] ?? '')] = $byDay['ordinal'];
        }

        if ($freq === 'DAILY' || $freq === 'WEEKLY') {
            if ($rule->getByMonthDay() !== [] || in_array(true, array_map(
                static fn (?int $ordinal): bool => $ordinal !== null,
                $days
            ), true)) {
                return 0;
            }
            if ($freq === 'WEEKLY') {
                return $days === [] ? 1 : count($days);
            }
            // DAILY: one per day, or with BYDAY that many per week, which
            // only lines up with whole days when INTERVAL is 1.
            if ($days === []) {
                return 1;
            }

            return 0;
        }

        $monthHits = $this->guaranteedHitsPerMonth($rule, $days, $start);
        if ($freq === 'MONTHLY') {
            return $monthHits;
        }
        if ($rule->getByMonth() === [] && $days !== []) {
            // Without BYMONTH, a yearly BYDAY ordinal counts within the year.
            return in_array(true, array_map(
                static fn (?int $ordinal): bool => $ordinal !== null,
                $days
            ), true) ? 0 : $monthHits;
        }

        return max(1, count($rule->getByMonth())) * $monthHits;
    }

    /**
     * @param array<string, int|null> $days BYDAY entries by day and ordinal
     */
    private function guaranteedHitsPerMonth(RRule $rule, array $days, \DateTimeImmutable $start): int
    {
        $monthDays = $rule->getByMonthDay();
        if ($monthDays !== [] && $days !== []) {
            return 0;
        }
        if ($monthDays !== []) {
            foreach ($monthDays as $day) {
                if ($day === 0 || abs($day) > 28) {
                    return 0;
                }
            }

            return count(array_unique($monthDays));
        }
        if ($days !== []) {
            $hits = 0;
            foreach ($days as $key => $ordinal) {
                // 1TU beside TU names no extra date.
                if ($ordinal !== null && array_key_exists(explode(':', $key)[0] . ':', $days)) {
                    continue;
                }
                $hits += match (true) {
                    $ordinal === null => 4,
                    abs($ordinal) >= 1 && abs($ordinal) <= 4 => 1,
                    default => 0,
                };
            }

            return $hits;
        }

        return (int) $start->format('j') <= 28 ? 1 : 0;
    }
}
