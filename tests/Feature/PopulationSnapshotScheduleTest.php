<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PopulationSnapshotScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedule_is_disabled_by_default(): void
    {
        $this->assertFalse((bool) config('population.snapshot.schedule_enabled'));

        $events = $this->snapshotEvents();

        $this->assertSame([], $events);
    }

    public function test_schedule_is_configured_when_enabled(): void
    {
        config(['population.snapshot.schedule_enabled' => true]);

        $events = $this->snapshotEvents();

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertSame('59 23 * * *', $event->expression);
        $this->assertSame('Asia/Manila', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
        $this->assertStringContainsString('population:snapshot', $event->command);
    }

    public function test_snapshot_configuration_defaults_are_safe(): void
    {
        $this->assertSame('Asia/Manila', config('population.snapshot.timezone'));
        $this->assertSame('23:59', config('population.snapshot.run_time'));
        $this->assertSame(1, config('population.snapshot.source_version'));
    }

    /** @return array<int, Event> */
    private function snapshotEvents(): array
    {
        $this->artisan('schedule:list')->assertSuccessful();

        return array_values(array_filter(
            app(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'population:snapshot'),
        ));
    }
}
