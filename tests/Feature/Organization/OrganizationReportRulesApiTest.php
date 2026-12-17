<?php

namespace Tests\Feature\Organization;

use App\Organization\Enums\OrganizationRole;
use App\Organization\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Organization\Concerns\BuildsOrganizationActors;
use Tests\Feature\Organization\Support\ScratchDatabaseWhitelist;
use Tests\TestCase;

class OrganizationReportRulesApiTest extends TestCase
{
    use BuildsOrganizationActors, RefreshDatabase;

    protected function setUpTraits()
    {
        $connection = (string) config('database.default');
        ScratchDatabaseWhitelist::assertAllowed((array) config("database.connections.{$connection}"));

        return parent::setUpTraits();
    }

    public function test_summary_endpoint_rejects_an_unsupported_range(): void
    {
        $organization = Organization::factory()->create();
        $this->actingAsDashboard($this->makeOrgUser($organization, OrganizationRole::ORG_ADMIN));

        $this->getJson("/api/v1/organizations/{$organization->id}/reports/summary?range=14d")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('range');
    }
}
