<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\PivotRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\TestCase;

class OrganizationEventReadTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->organization = Organization::factory()->create(['timezone' => 'Australia/Sydney']);
    }

    // Access

    public function test_a_token_is_required(): void
    {
        $event = $this->makeEvent();

        $this->getJson($this->url())->assertUnauthorized();
        $this->getJson($this->url("/{$event->id}"))->assertUnauthorized();
    }

    #[DataProvider('viewers')]
    public function test_permitted_roles_can_list_and_show(?OrganizationRole $orgRole, ?PivotRole $pivotRole): void
    {
        $event = $this->makeEvent();
        $this->actingAsDashboard($pivotRole
            ? $this->makeStaff($pivotRole)
            : $this->makeOrgUser($this->organization, $orgRole));

        $this->getJson($this->url())->assertOk()->assertJsonPath('data.0.id', $event->id);
        $this->getJson($this->url("/{$event->id}"))->assertOk()->assertJsonPath('data.id', $event->id);
    }

    public static function viewers(): array
    {
        return [
            'owner' => [OrganizationRole::ORG_OWNER, null],
            'admin' => [OrganizationRole::ORG_ADMIN, null],
            'super admin' => [null, PivotRole::PIVOT_SUPER_ADMIN],
            'support' => [null, PivotRole::PIVOT_SUPPORT],
        ];
    }

    public function test_an_analyst_is_forbidden(): void
    {
        $event = $this->makeEvent();
        $this->actingAsRole(OrganizationRole::ORG_ANALYST);

        foreach ([$this->url(), $this->url("/{$event->id}")] as $url) {
            $this->getJson($url)
                ->assertForbidden()
                ->assertExactJson(['message' => "You do not have permission to view this organization's events."]);
        }
    }

    public function test_a_member_without_dashboard_access_is_forbidden(): void
    {
        $this->actingAsRole(OrganizationRole::ORG_MEMBER);

        $this->getJson($this->url())->assertForbidden();
    }

    public function test_an_admin_of_another_organization_cannot_see_this_one(): void
    {
        $event = $this->makeEvent();
        $this->actingAsDashboard($this->makeOrgUser(Organization::factory()->create(), OrganizationRole::ORG_OWNER));

        foreach ([$this->url(), $this->url("/{$event->id}")] as $url) {
            $this->getJson($url)->assertNotFound()->assertExactJson(['message' => 'Organization not found.']);
        }
    }

    public function test_another_organizations_event_is_not_found_here(): void
    {
        $other = OrganizationEvent::factory()->create();
        $this->actingAsRole(OrganizationRole::ORG_OWNER);

        foreach ([$other->id, 999999] as $id) {
            $this->getJson($this->url("/{$id}"))->assertNotFound()->assertExactJson(['message' => 'Event not found.']);
        }

        $this->getJson($this->url('/not-a-number'))->assertNotFound();
        $this->getJson($this->url())->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_suspended_organization_is_blocked_for_its_admins(): void
    {
        $this->organization = Organization::factory()->suspended()->create();
        $this->actingAsDashboard($this->makeStaff(PivotRole::PIVOT_SUPPORT));
        $this->getJson($this->url())->assertOk();

        $this->app['auth']->forgetGuards();
        $owner = $this->makeOrgUser($this->organization, OrganizationRole::ORG_OWNER);
        $this->actingAsDashboard($owner);

        $this->getJson($this->url())->assertForbidden();
    }

    // Response shape

    public function test_a_record_has_the_documented_fields(): void
    {
        $creator = $this->makeUser();
        $event = $this->makeEvent([
            'created_by' => $creator->id,
            'starts_at' => '2027-01-15 10:00:00',
            'ends_at' => '2027-01-15 10:45:00',
            'image_path' => 'organizations/1/events/picture.jpg',
        ]);
        $this->actingAsRole(OrganizationRole::ORG_ADMIN);

        $data = $this->getJson($this->url("/{$event->id}"))->assertOk()->json('data');

        $this->assertSame([
            'id', 'title', 'description', 'category', 'format', 'location', 'meeting_url', 'starts_at', 'ends_at',
            'capacity', 'image_url', 'status', 'registered_count', 'created_by', 'created_at', 'updated_at',
        ], array_keys($data));
        $this->assertSame('wellbeing', $data['category']);
        $this->assertSame('in_person', $data['format']);
        $this->assertSame('draft', $data['status']);
        // UTC, whatever the organization's timezone.
        $this->assertSame('2027-01-15T10:00:00.000000Z', $data['starts_at']);
        $this->assertSame('2027-01-15T10:45:00.000000Z', $data['ends_at']);
        $this->assertStringEndsWith('/storage/organizations/1/events/picture.jpg', $data['image_url']);
        $this->assertSame(0, $data['registered_count']);
        $this->assertSame(['id' => $creator->id, 'name' => $creator->name], $data['created_by']);
    }

    public function test_missing_image_and_creator_are_null(): void
    {
        $event = $this->makeEvent();
        $this->actingAsRole(OrganizationRole::ORG_ADMIN);

        // The structure check matters: a missing key would also read as null below.
        $this->getJson($this->url("/{$event->id}"))
            ->assertOk()
            ->assertJsonStructure(['data' => ['image_url', 'created_by']])
            ->assertJsonPath('data.image_url', null)
            ->assertJsonPath('data.created_by', null);
    }

    // Lists

    public function test_status_and_when_filters_and_sort_order(): void
    {
        $older = $this->makeEvent(['starts_at' => now()->subDays(5), 'ends_at' => now()->subDays(5)->addHour()]);
        $recent = $this->makeEvent(['starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour()]);
        $running = $this->makeEvent(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        $later = $this->makeEvent(['starts_at' => now()->addDays(9), 'ends_at' => now()->addDays(9)->addHour()]);
        $soon = $this->makeEvent(['starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(), 'status' => 'published']);
        $this->actingAsRole(OrganizationRole::ORG_ADMIN);

        $this->assertIds([$running, $soon, $later], '?when=upcoming');
        $this->assertIds([$recent, $older], '?when=past');
        $this->assertIds([$later, $soon, $running, $recent, $older], '');
        $this->assertIds([$soon], '?status=published');
        $this->assertIds([$running, $later], '?status=draft&when=upcoming');
        $this->assertIds([], '?status=cancelled');
    }

    public function test_search_matches_the_title_ignoring_case_and_treats_wildcards_as_text(): void
    {
        $talk = $this->makeEvent(['title' => 'Mental Health Talk', 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(4)]);
        $percent = $this->makeEvent(['title' => '100% focus day', 'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(4)]);
        $underscore = $this->makeEvent(['title' => 'team_social', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(4)]);
        $this->actingAsRole(OrganizationRole::ORG_ADMIN);

        $this->assertIds([$talk], '?search=health');
        $this->assertIds([$percent], '?search=%25');
        $this->assertIds([$underscore], '?search=_');
        $this->assertIds([], '?search=%5C');
        $this->assertIds([$talk, $percent, $underscore], '?search=');
    }

    public function test_pagination(): void
    {
        OrganizationEvent::factory()->count(3)->for($this->organization)->create();
        $this->actingAsRole(OrganizationRole::ORG_ADMIN);

        $this->getJson($this->url())->assertOk()->assertJsonPath('meta.per_page', 25);

        $this->getJson($this->url('?per_page=2&page=2'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3);
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_are_rejected(string $query, string $field): void
    {
        $this->actingAsRole(OrganizationRole::ORG_ADMIN);

        $this->getJson($this->url($query))->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public static function invalidFilters(): array
    {
        return [
            'status' => ['?status=archived', 'status'],
            'when' => ['?when=today', 'when'],
            'search too long' => ['?search='.str_repeat('a', 121), 'search'],
            'page zero' => ['?page=0', 'page'],
            'per page zero' => ['?per_page=0', 'per_page'],
            'per page above 100' => ['?per_page=101', 'per_page'],
        ];
    }

    // Helpers

    private function url(string $suffix = ''): string
    {
        return "/api/v1/organizations/{$this->organization->id}/events{$suffix}";
    }

    private function makeEvent(array $attributes = []): OrganizationEvent
    {
        return OrganizationEvent::factory()->for($this->organization)->create($attributes);
    }

    private function actingAsRole(OrganizationRole $role): void
    {
        $this->actingAsDashboard($this->makeOrgUser($this->organization, $role));
    }

    /** @param  list<OrganizationEvent>  $expected */
    private function assertIds(array $expected, string $query): void
    {
        $this->assertSame(
            array_map(fn (OrganizationEvent $event) => $event->id, $expected),
            $this->getJson($this->url($query))->assertOk()->json('data.*.id'),
            "Unexpected records for [{$query}].",
        );
    }
}
