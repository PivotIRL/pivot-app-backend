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

        $this->getJson($this->url())->assertOk()->assertJsonPath('data.0.id', (string) $event->id);
        $this->getJson($this->url("/{$event->id}"))->assertOk()->assertJsonPath('data.id', (string) $event->id);
    }

    public static function viewers(): array
    {
        return [
            'owner' => [OrganizationRole::ORG_OWNER, null],
            'admin' => [OrganizationRole::ORG_ADMIN, null],
            'analyst' => [OrganizationRole::ORG_ANALYST, null],
            'super admin' => [null, PivotRole::PIVOT_SUPER_ADMIN],
            'support' => [null, PivotRole::PIVOT_SUPPORT],
        ];
    }

    // Full member coverage (drafts, hidden events, writes) is in OrganizationMemberReadOnlyAccessTest.
    public function test_a_member_can_list_and_show_published_events(): void
    {
        $event = $this->makeEvent(['status' => 'published']);
        $this->actingAsRole(OrganizationRole::ORG_MEMBER);

        $this->getJson($this->url())->assertOk()->assertJsonPath('data.0.id', (string) $event->id);
        $this->getJson($this->url("/{$event->id}"))->assertOk()->assertJsonPath('data.id', (string) $event->id);
    }

    public function test_a_suspended_member_is_forbidden(): void
    {
        $member = $this->makeMember($this->organization);
        $member->organizationMemberships()->update(['status' => 'suspended']);
        $this->actingAsDashboard($member);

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

        // The Organization Hub's fields come first and unchanged, then the newer ones.
        $this->assertSame([
            'id', 'organization_id', 'title', 'description', 'location', 'meeting_url', 'starts_at', 'ends_at',
            'is_active', 'created_at', 'rsvp_count',
            'category', 'format', 'capacity', 'image_url', 'status', 'registered_count', 'created_by', 'updated_at',
        ], array_keys($data));
        $this->assertSame((string) $event->id, $data['id']);
        $this->assertSame($this->organization->id, $data['organization_id']);
        $this->assertTrue($data['is_active']);
        $this->assertSame('wellbeing', $data['category']);
        $this->assertSame('in_person', $data['format']);
        $this->assertSame('draft', $data['status']);
        // UTC, whatever the organization's timezone.
        $this->assertSame('2027-01-15T10:00:00.000000Z', $data['starts_at']);
        $this->assertSame('2027-01-15T10:45:00.000000Z', $data['ends_at']);
        $this->assertStringEndsWith('/storage/organizations/1/events/picture.jpg', $data['image_url']);
        $this->assertSame(0, $data['registered_count']);
        $this->assertSame(0, $data['rsvp_count']);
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

        // The Hub list was always soonest first; that order is kept for every filter.
        $this->assertIds([$running, $soon, $later], '?when=upcoming');
        $this->assertIds([$older, $recent], '?when=past');
        $this->assertIds([$older, $recent, $running, $soon, $later], '');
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
        $this->assertIds([$underscore, $percent, $talk], '?search=');
    }

    public function test_the_list_is_not_paginated_and_counts_rsvps(): void
    {
        $events = OrganizationEvent::factory()->count(30)->for($this->organization)->create();
        $member = $this->makeUser();
        $events->first()->toggleRsvpFor($member->id);
        $this->actingAsRole(OrganizationRole::ORG_ADMIN);

        $response = $this->getJson($this->url())->assertOk();

        $this->assertCount(30, $response->json('data'));
        $this->assertArrayNotHasKey('meta', $response->json());
        $this->assertArrayNotHasKey('links', $response->json());
        $this->assertSame([1], array_values(array_filter(array_column($response->json('data'), 'rsvp_count'))));
        $this->assertSame(1, $this->getJson($this->url("/{$events->first()->id}"))->json('data.registered_count'));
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
            array_map(fn (OrganizationEvent $event) => (string) $event->id, $expected),
            $this->getJson($this->url($query))->assertOk()->json('data.*.id'),
            "Unexpected records for [{$query}].",
        );
    }
}
