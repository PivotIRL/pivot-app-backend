<?php

namespace App\Organization\Services;

use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\TeamFocusSessionStatus;
use App\Organization\Enums\TeamMemberRole;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationMembership;
use App\Organization\Models\OrganizationTeam;
use App\Organization\Models\OrganizationTeamMember;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrganizationTeamService
{
    public function __construct(
        protected AuditLogger $audit,
    ) {}

    /**
     * List teams in an organization. When $onlyForUserId is provided, restrict to teams that user belongs to.
     *
     * @return Collection<int, OrganizationTeam>
     */
    public function list(Organization $organization, ?int $onlyForUserId = null, ?string $search = null): Collection
    {
        $query = OrganizationTeam::query()
            ->where('organization_id', $organization->id)
            ->whereNull('archived_at')
            ->with([
                'members.user',
                'activeFocusSession.urgentContact',
                'activeFocusSession.creator',
                'activeFocusSession.activity.hobby',
                'activeFocusSession.participants.user',
            ])
            ->withCount('members')
            ->orderBy('name');

        if ($onlyForUserId !== null) {
            $query->whereHas('members', fn ($q) => $q->where('user_id', $onlyForUserId));
        }

        if ($search !== null && trim($search) !== '') {
            $term = '%'.strtolower(trim($search)).'%';
            $query->whereRaw('LOWER(name) LIKE ?', [$term]);
        }

        return $query->get();
    }

    public function loadWithRoster(OrganizationTeam $team): OrganizationTeam
    {
        return $team->load([
            'members' => fn ($q) => $q
                ->orderByRaw("CASE WHEN role = 'leader' THEN 0 ELSE 1 END")
                ->orderBy('joined_at'),
            'members.user',
            'activeFocusSession.urgentContact',
            'activeFocusSession.creator',
            'activeFocusSession.activity.hobby',
            'activeFocusSession.participants.user',
        ])->loadCount('members');
    }

    /**
     * @param  list<array{user_id: int, role?: string}>  $initialMembers
     */
    public function create(
        Organization $organization,
        string $name,
        ?string $description,
        User $actor,
        array $initialMembers = [],
    ): OrganizationTeam {
        $trimmedName = trim($name);
        $this->assertUniqueName($organization, $trimmedName);

        return DB::transaction(function () use ($organization, $trimmedName, $description, $actor, $initialMembers) {
            $team = OrganizationTeam::query()->create([
                'organization_id' => $organization->id,
                'name' => $trimmedName,
                'description' => $description !== null ? trim($description) : null,
                'created_by' => $actor->id,
            ]);

            if ($initialMembers !== []) {
                $this->syncOrAddMembers($organization, $team, $initialMembers, $actor, logAudit: false);
            }

            $this->audit->record(
                action: AuditAction::ORGANIZATION_TEAM_CREATED,
                organization: $organization,
                target: $team,
                metadata: [
                    'name' => $team->name,
                    'initial_member_count' => count($initialMembers),
                ],
                actor: $actor,
            );

            return $this->loadWithRoster($team);
        });
    }

    public function update(
        Organization $organization,
        OrganizationTeam $team,
        ?string $name,
        ?string $description,
        User $actor,
    ): OrganizationTeam {
        $updates = [];
        if ($name !== null) {
            $trimmedName = trim($name);
            $this->assertUniqueName($organization, $trimmedName, ignoreTeamId: $team->id);
            $updates['name'] = $trimmedName;
        }
        if ($description !== null) {
            $updates['description'] = trim($description) === '' ? null : trim($description);
        }

        if ($updates !== []) {
            $team->update($updates);

            $this->audit->record(
                action: AuditAction::ORGANIZATION_TEAM_UPDATED,
                organization: $organization,
                target: $team,
                metadata: $updates,
                actor: $actor,
            );
        }

        return $this->loadWithRoster($team);
    }

    public function delete(Organization $organization, OrganizationTeam $team, User $actor): void
    {
        $hasActiveSession = $team->focusSessions()
            ->where('status', TeamFocusSessionStatus::ACTIVE->value)
            ->exists();

        if ($hasActiveSession) {
            throw ValidationException::withMessages([
                'team' => ['Cancel the active Team Focus Session before deleting this team.'],
            ]);
        }

        $team->delete();

        $this->audit->record(
            action: AuditAction::ORGANIZATION_TEAM_DELETED,
            organization: $organization,
            target: $team,
            metadata: ['name' => $team->name],
            actor: $actor,
        );
    }

    /**
     * @param  list<array{user_id: int, role?: string}>  $members
     */
    public function addMembers(
        Organization $organization,
        OrganizationTeam $team,
        array $members,
        User $actor,
    ): OrganizationTeam {
        return DB::transaction(function () use ($organization, $team, $members, $actor) {
            $this->syncOrAddMembers($organization, $team, $members, $actor, logAudit: true);

            return $this->loadWithRoster($team);
        });
    }

    public function updateMemberRole(
        Organization $organization,
        OrganizationTeam $team,
        int $userId,
        TeamMemberRole $role,
        User $actor,
    ): OrganizationTeam {
        $member = OrganizationTeamMember::query()
            ->where('organization_team_id', $team->id)
            ->where('user_id', $userId)
            ->first();

        if (! $member) {
            throw ValidationException::withMessages([
                'user_id' => ['This user is not a member of the team.'],
            ]);
        }

        $previousRole = $member->role;
        $member->update(['role' => $role]);

        $this->audit->record(
            action: AuditAction::ORGANIZATION_TEAM_MEMBER_ROLE_UPDATED,
            organization: $organization,
            target: $team,
            metadata: [
                'user_id' => $userId,
                'previous_role' => $previousRole->value,
                'role' => $role->value,
            ],
            actor: $actor,
        );

        return $this->loadWithRoster($team);
    }

    public function removeMember(
        Organization $organization,
        OrganizationTeam $team,
        int $userId,
        User $actor,
    ): OrganizationTeam {
        $member = OrganizationTeamMember::query()
            ->where('organization_team_id', $team->id)
            ->where('user_id', $userId)
            ->first();

        if (! $member) {
            throw ValidationException::withMessages([
                'user_id' => ['This user is not a member of the team.'],
            ]);
        }

        $member->delete();

        $this->audit->record(
            action: AuditAction::ORGANIZATION_TEAM_MEMBER_REMOVED,
            organization: $organization,
            target: $team,
            metadata: ['user_id' => $userId],
            actor: $actor,
        );

        return $this->loadWithRoster($team);
    }

    /**
     * @param  list<array{user_id: int, role?: string}>  $members
     */
    private function syncOrAddMembers(
        Organization $organization,
        OrganizationTeam $team,
        array $members,
        User $actor,
        bool $logAudit,
    ): void {
        $userIds = array_values(array_unique(array_map(fn ($m) => (int) $m['user_id'], $members)));

        $activeMemberIds = OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('status', MembershipStatus::ACTIVE->value)
            ->whereIn('user_id', $userIds)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $invalid = array_values(array_diff($userIds, $activeMemberIds));
        if ($invalid !== []) {
            throw ValidationException::withMessages([
                'members' => ['All team members must be active members of this organization.'],
            ]);
        }

        foreach ($members as $entry) {
            $userId = (int) $entry['user_id'];
            $role = TeamMemberRole::tryFrom((string) ($entry['role'] ?? 'member')) ?? TeamMemberRole::MEMBER;

            OrganizationTeamMember::query()->updateOrCreate(
                [
                    'organization_team_id' => $team->id,
                    'user_id' => $userId,
                ],
                [
                    'organization_id' => $organization->id,
                    'role' => $role,
                    'added_by' => $actor->id,
                    'joined_at' => now(),
                ],
            );
        }

        if ($logAudit) {
            $this->audit->record(
                action: AuditAction::ORGANIZATION_TEAM_MEMBER_ADDED,
                organization: $organization,
                target: $team,
                metadata: ['user_ids' => $userIds],
                actor: $actor,
            );
        }
    }

    private function assertUniqueName(Organization $organization, string $name, ?int $ignoreTeamId = null): void
    {
        $query = OrganizationTeam::query()
            ->where('organization_id', $organization->id)
            ->whereNull('deleted_at')
            ->whereRaw('LOWER(name) = ?', [strtolower($name)]);

        if ($ignoreTeamId !== null) {
            $query->where('id', '!=', $ignoreTeamId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'name' => ['A team with this name already exists in this organization.'],
            ]);
        }
    }
}
