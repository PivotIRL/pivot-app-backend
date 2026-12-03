<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\ActivityFormat;
use App\Organization\Enums\ActivityStatus;
use App\Organization\Enums\EventCategory;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationEvent;
use App\Organization\Models\OrganizationWorkshop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrganizationActivityDataTest extends TestCase
{
    use RefreshDatabase;

    public static function activities(): array
    {
        return [
            'event' => [OrganizationEvent::class, 'events', 'organization_event'],
            'workshop' => [OrganizationWorkshop::class, 'workshops', 'organization_workshop'],
        ];
    }

    #[DataProvider('activities')]
    public function test_it_saves_and_casts_the_shared_fields(string $model, string $relation, string $morphName): void
    {
        $created = $model::factory()->online()->published()->create()->fresh();

        $this->assertSame(ActivityFormat::ONLINE, $created->format);
        $this->assertSame(ActivityStatus::PUBLISHED, $created->status);
        $this->assertNull($created->location);
        $this->assertSame('UTC', $created->starts_at->timezoneName);
        $this->assertTrue($created->ends_at->gt($created->starts_at));
        $this->assertSame(0, $created->registeredCount());
        $this->assertSame($morphName, $created->getMorphClass());
    }

    #[DataProvider('activities')]
    public function test_an_organization_only_sees_its_own_records(string $model, string $relation): void
    {
        $organization = Organization::factory()->create();
        $own = $model::factory()->for($organization)->create();
        $model::factory()->create();

        $this->assertSame([$own->id], $organization->{$relation}()->pluck('id')->all());
        $this->assertTrue($own->organization->is($organization));
    }

    #[DataProvider('activities')]
    public function test_upcoming_and_past_are_split_by_the_end_time(string $model): void
    {
        $this->freezeSecond();
        $past = $model::factory()->past()->create();
        $endingNow = $model::factory()->create(['starts_at' => now()->subHour(), 'ends_at' => now()]);
        $running = $model::factory()->create(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        $future = $model::factory()->create();

        $this->assertEqualsCanonicalizing([$running->id, $future->id], $model::query()->upcoming()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$past->id, $endingNow->id], $model::query()->past()->pluck('id')->all());
        $this->assertTrue($endingNow->hasEnded());
        $this->assertFalse($running->hasEnded());
    }

    public function test_each_type_keeps_its_own_field(): void
    {
        $this->assertSame(EventCategory::WELLBEING, OrganizationEvent::factory()->create()->fresh()->category);

        $workshop = OrganizationWorkshop::factory()->create(['facilitator_name' => 'Aoife Byrne'])->fresh();

        $this->assertSame('Aoife Byrne', $workshop->facilitator_name);
        $this->assertSame(20, $workshop->capacity);
    }

    public function test_status_changes_follow_the_agreed_rules(): void
    {
        $allowed = [
            'draft' => ['draft', 'published', 'cancelled'],
            'published' => ['published', 'cancelled'],
            'cancelled' => ['cancelled'],
        ];

        foreach (ActivityStatus::cases() as $from) {
            foreach (ActivityStatus::cases() as $to) {
                $this->assertSame(
                    in_array($to->value, $allowed[$from->value], true),
                    $from->canChangeTo($to),
                    "{$from->value} to {$to->value}",
                );
            }
        }
    }
}
