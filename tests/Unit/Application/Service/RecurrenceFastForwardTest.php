<?php

declare(strict_types=1);

namespace WebCalendar\Core\Tests\Unit\Application\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WebCalendar\Core\Application\Service\RecurrenceService;
use WebCalendar\Core\Domain\Entity\Event;
use WebCalendar\Core\Domain\ValueObject\AccessLevel;
use WebCalendar\Core\Domain\ValueObject\DateRange;
use WebCalendar\Core\Domain\ValueObject\EventId;
use WebCalendar\Core\Domain\ValueObject\EventType;
use WebCalendar\Core\Domain\ValueObject\ExDate;
use WebCalendar\Core\Domain\ValueObject\Recurrence;
use WebCalendar\Core\Domain\ValueObject\RecurrenceRule;

/**
 * expand() starts generation of every rule without COUNT just before the
 * range rather than at DTSTART, so a series' age no longer sets the cost of
 * every view; a COUNT series too long to reach the range is refused.
 * The shortcut must never change which occurrences come back: each case is
 * checked against an expansion over a range that starts at DTSTART (which
 * nothing can shorten), filtered to the window.
 */
final class RecurrenceFastForwardTest extends TestCase
{
    private RecurrenceService $service;

    protected function setUp(): void
    {
        $this->service = new RecurrenceService();
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function rules(): array
    {
        return [
            'daily' => ['FREQ=DAILY', '2019-01-01 09:00', '2026-03-01', '2026-03-31'],
            'every 3 days' => ['FREQ=DAILY;INTERVAL=3', '2018-05-17 09:00', '2026-03-01', '2026-03-31'],
            'weekdays' => ['FREQ=WEEKLY;BYDAY=MO,WE,FR', '2017-01-04 18:30', '2026-03-01', '2026-03-31'],
            'fortnightly, start off its days' => ['FREQ=WEEKLY;INTERVAL=2;BYDAY=TU,TH', '2016-02-03 08:00', '2026-03-01', '2026-03-31'],
            'fortnightly plain' => ['FREQ=WEEKLY;INTERVAL=2', '2015-07-06 12:00', '2026-03-01', '2026-04-30'],
            'daily in March only' => ['FREQ=DAILY;BYMONTH=3', '2014-03-10 07:00', '2026-03-01', '2026-03-31'],
            'until inside the window' => ['FREQ=DAILY;UNTIL=20260315T235959Z', '2016-01-01 09:00', '2026-03-01', '2026-03-31'],
            'until before the window' => ['FREQ=WEEKLY;UNTIL=20250101T000000Z', '2016-01-01 09:00', '2026-03-01', '2026-03-31'],
            'window one day long' => ['FREQ=WEEKLY;INTERVAL=3;BYDAY=SA', '2013-06-01 10:00', '2026-03-14', '2026-03-14'],
            'window right after start' => ['FREQ=DAILY;INTERVAL=2', '2026-02-20 09:00', '2026-03-01', '2026-03-10'],
            'daily with BYSETPOS' => ['FREQ=DAILY;BYSETPOS=1', '2001-01-01 09:00', '2026-03-01', '2026-03-31'],
            'monthly from the 31st' => ['FREQ=MONTHLY', '2010-01-31 09:00', '2026-03-01', '2026-08-31'],
            'monthly on the 31st' => ['FREQ=MONTHLY;BYMONTHDAY=31', '2009-05-31 09:00', '2026-01-01', '2026-12-31'],
            'last weekday of the month' => ['FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1', '2005-07-29 17:00', '2026-03-01', '2026-05-31'],
            'fifth Sunday every five months' => ['FREQ=MONTHLY;INTERVAL=5;BYDAY=5SU', '1999-01-31 10:00', '2026-01-01', '2027-12-31'],
            'leap day' => ['FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=29', '1988-02-29 08:00', '2028-02-01', '2028-02-29'],
            'yearly from a leap day' => ['FREQ=YEARLY', '1992-02-29 08:00', '2026-01-01', '2028-12-31'],
            'every day, as a yearly rule' => ['FREQ=YEARLY;BYMONTH=1,2,3,4,5,6,7,8,9,10,11,12;BYDAY=SU,MO,TU,WE,TH,FR,SA', '1990-06-15 09:00', '2026-03-01', '2026-03-31'],
            'yearly by week number' => ['FREQ=YEARLY;BYWEEKNO=1;BYDAY=MO', '1995-01-02 09:00', '2026-01-01', '2027-01-31'],
            'every other year' => ['FREQ=YEARLY;INTERVAL=2;BYMONTH=6', '1983-06-10 09:00', '2026-01-01', '2029-12-31'],
        ];
    }

    #[DataProvider('rules')]
    public function testFastForwardKeepsExactlyTheSameOccurrences(
        string $rule,
        string $start,
        string $from,
        string $to,
    ): void {
        $event = $this->series($rule, $start);
        $window = $this->range($from, $to);

        $this->assertSame(
            $this->reference($event, $window),
            $this->starts($this->service->expand($event, $window))
        );
    }

    public function testExDatesInsideTheWindowStillApply(): void
    {
        $event = $this->series('FREQ=DAILY', '2018-01-01 09:00', new ExDate([
            new \DateTimeImmutable('2026-03-05'),
            new \DateTimeImmutable('2026-03-06'),
        ]));
        $window = $this->range('2026-03-01', '2026-03-10');

        $got = $this->starts($this->service->expand($event, $window));

        $this->assertSame($this->reference($event, $window), $got);
        $this->assertNotContains('2026-03-05 09:00', $got);
        $this->assertCount(8, $got);
    }

    public function testCountRulesAreNotMoved(): void
    {
        // COUNT counts from DTSTART; 10 daily occurrences from 2026-02-25
        // end on 2026-03-06.
        $event = $this->series('FREQ=DAILY;COUNT=10', '2026-02-25 09:00');

        $got = $this->starts($this->service->expand($event, $this->range('2026-03-01', '2026-03-31')));

        $this->assertSame(['2026-03-01 09:00', '2026-03-02 09:00', '2026-03-03 09:00', '2026-03-04 09:00',
            '2026-03-05 09:00', '2026-03-06 09:00'], $got);
    }

    public function testASeriesFromTheYear1000IsCheapToView(): void
    {
        $event = $this->series('FREQ=DAILY', '1000-01-01 09:00');

        $t = microtime(true);
        $got = $this->service->expand($event, $this->range('2026-03-01', '2026-03-31'));
        $elapsed = microtime(true) - $t;

        $this->assertCount(31, $got);
        $this->assertSame('2026-03-01 09:00', $got[0]->getStart()->format('Y-m-d H:i'));
        $this->assertLessThan(0.5, $elapsed, 'cost must not grow with the series age');
    }

    /** @return array<string, array{string, string}> */
    public static function expensiveSeries(): array
    {
        return [
            'daily, huge COUNT, from 1800' => ['FREQ=DAILY;COUNT=2000000000', '1800-01-01 09:00'],
            'daily, huge COUNT, from 1000' => ['FREQ=DAILY;COUNT=2000000000', '1000-01-01 09:00'],
            'daily BYSETPOS from 1800' => ['FREQ=DAILY;BYSETPOS=1', '1800-01-01 09:00'],
            'every day as a yearly rule from 1800' => [
                'FREQ=YEARLY;BYMONTH=1,2,3,4,5,6,7,8,9,10,11,12;BYDAY=SU,MO,TU,WE,TH,FR,SA',
                '1800-01-01 09:00',
            ],
            'every weekday as a monthly rule from 1000' => ['FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR', '1000-01-01 09:00'],
        ];
    }

    #[DataProvider('expensiveSeries')]
    public function testAnOldSeriesIsCheapToViewOrRefused(string $rule, string $start): void
    {
        $event = $this->series($rule, $start);

        $t = microtime(true);
        try {
            $this->service->expand($event, $this->range('2027-01-01', '2027-01-31'));
        } catch (\DomainException $e) {
            $this->assertStringContainsString('too long', $e->getMessage());
        }

        $this->assertLessThan(0.5, microtime(true) - $t, 'cost must not grow with the series age');
    }

    public function testAHugeCountSeriesFromLongAgoIsRefused(): void
    {
        $this->expectException(\DomainException::class);

        $this->service->expand(
            $this->series('FREQ=DAILY;COUNT=2000000000', '1800-01-01 09:00'),
            $this->range('2027-01-01', '2027-01-31')
        );
    }

    public function testAShortFinishedCountSeriesFromLongAgoIsNotRefused(): void
    {
        foreach (['FREQ=WEEKLY;BYDAY=TU,TH;COUNT=12', 'FREQ=MONTHLY;BYDAY=2TU;COUNT=12', 'FREQ=DAILY;COUNT=30'] as $rule) {
            $this->assertSame(
                [],
                $this->service->expand($this->series($rule, '1900-01-02 09:00'), $this->range('2027-01-01', '2027-01-31')),
                $rule
            );
        }
    }

    public function testAnOldYearlyHolidayStillAppears(): void
    {
        $event = $this->series('FREQ=YEARLY;BYMONTH=7;BYMONTHDAY=4', '1776-07-04 12:00');

        $got = $this->starts($this->service->expand($event, $this->range('2026-07-01', '2026-07-31')));

        $this->assertSame(['2026-07-04 12:00'], $got);
    }

    private function series(string $rule, string $start, ?ExDate $exDate = null): Event
    {
        return new Event(
            id: new EventId(1),
            uid: 'series',
            name: 'Series',
            description: '',
            location: '',
            start: new \DateTimeImmutable($start),
            duration: 60,
            createdBy: 'alice',
            type: EventType::REPEATING_EVENT,
            access: AccessLevel::PUBLIC,
            recurrence: new Recurrence(new RecurrenceRule($rule), $exDate ?? new ExDate()),
        );
    }

    private function range(string $from, string $to): DateRange
    {
        return new DateRange(
            new \DateTimeImmutable($from . ' 00:00:00'),
            new \DateTimeImmutable($to . ' 23:59:59')
        );
    }

    /** @return list<string> */
    private function reference(Event $event, DateRange $window): array
    {
        $whole = new DateRange($event->start(), $window->endDate());
        $all = $this->service->expand($event, $whole);

        return array_values(array_filter(
            $this->starts($all),
            static fn (string $s): bool => $s >= $window->startDate()->format('Y-m-d H:i')
        ));
    }

    /**
     * @param array<\Icalendar\Recurrence\Occurrence> $occurrences
     * @return list<string>
     */
    private function starts(array $occurrences): array
    {
        return array_values(array_map(
            static fn ($o): string => $o->getStart()->format('Y-m-d H:i'),
            $occurrences
        ));
    }
}
