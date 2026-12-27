<?php

namespace App\Organization\Services;

use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationDashboardAccountStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Exceptions\OrganizationActionException;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDashboardAccount;
use App\Organization\Models\OrganizationMembership;
use App\Organization\Models\OrganizationRoleAssignment;
use App\Organization\Repositories\Contracts\OrganizationDashboardAccountRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationDashboardResetCodeRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationMembershipRepositoryInterface;
use App\Organization\Repositories\Contracts\OrganizationRoleAssignmentRepositoryInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Provisions and edits Corporate Portal login accounts (User + OrganizationDashboardAccount +
 * OrganizationRoleAssignment) from the Pivot Admin Dashboard.
 *
 * Keeps dashboard credentials strictly isolated from mobile users.password and prevents
 * cross-organization account collisions.
 */
class AdminOrganizationPortalUserService
{
    public function __construct(
        protected OrganizationDashboardAccountRepositoryInterface $accounts,
        protected OrganizationRoleAssignmentRepositoryInterface $roleAssignments,
        protected OrganizationMembershipRepositoryInterface $memberships,
        protected OrganizationDashboardResetCodeRepositoryInterface $resetCodes,
        protected AuditLogger $audit,
    ) {}

    /**
     * Current administrative portal users for an organization, one entry per user,
     * ordered by role rank (Owner, Admin, Analyst) then name.
     *
     * @return Collection<int, array{
     *     user_id: int,
     *     name: string,
     *     email: string,
     *     role: OrganizationRole,
     *     account_status: ?OrganizationDashboardAccountStatus,
     *     is_disabled: bool,
     *     has_password: bool,
     *     last_login_at: ?\Illuminate\Support\Carbon,
     *     assigned_at: ?\Illuminate\Support\Carbon,
     * }>
     */
    public function listFor(Organization $organization): Collection
    {
        return $this->activeAdminAssignmentsFor($organization)
            ->groupBy('user_id')
            ->map(function (Collection $assignments): array {
                /** @var OrganizationRoleAssignment $primary */
                $primary = $assignments
                    ->sortByDesc(fn (OrganizationRoleAssignment $assignment) => $assignment->role->rank())
                    ->first();

                $user = $primary->user;
                $account = $user?->organizationDashboardAccount;

                return [
                    'user_id' => (int) $primary->user_id,
                    'name' => (string) ($user?->name ?? ''),
                    'email' => (string) ($account?->email ?? $user?->email ?? ''),
                    'role' => $primary->role,
                    'account_status' => $account?->status(),
                    'is_disabled' => $account?->isDisabled() ?? false,
                    'has_password' => $account?->hasPassword() ?? false,
                    'last_login_at' => $account?->last_login_at,
                    'assigned_at' => $primary->assigned_at,
                ];
            })
            ->sortBy(fn (array $row) => sprintf('%03d_%s', 100 - $row['role']->rank(), Str::lower($row['name'])))
            ->values();
    }

    /**
     * Active portal user IDs for this organization (used to validate submitted user_id fields on Edit).
     *
     * @return list<int>
     */
    public function activeUserIdsFor(Organization $organization): array
    {
        return OrganizationRoleAssignment::query()
            ->where('organization_id', $organization->id)
            ->whereNull('revoked_at')
            ->whereIn('role', OrganizationRole::administrativeRoles())
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Checks whether an email can be assigned to a portal user row without violating tenant isolation
     * or colliding with another user/dashboard account. Returns null when allowed, or an error message.
     */
    public function emailConflictMessage(
        string $email,
        ?Organization $organization = null,
        ?int $ignoreUserId = null,
    ): ?string {
        $normalized = Str::lower(trim($email));

        $existingAccount = $this->accounts->findByEmail($normalized);
        if ($existingAccount !== null && (int) $existingAccount->user_id !== $ignoreUserId) {
            return 'This email is already registered as a Corporate Portal login for another user.';
        }

        $existingUser = $this->accounts->findUserByEmail($normalized);
        if ($existingUser === null || (int) $existingUser->id === $ignoreUserId) {
            return null;
        }

        if ($ignoreUserId !== null) {
            return 'This email is already in use by another user.';
        }

        if ($existingUser->isPivotStaff()) {
            return 'This email belongs to a Pivot staff account and cannot be assigned as an organization contact.';
        }

        if ($this->accounts->findByUserId($existingUser->id) !== null) {
            return 'This user already has a Corporate Portal login account.';
        }

        $hasOtherOrgRole = OrganizationRoleAssignment::query()
            ->where('user_id', $existingUser->id)
            ->whereNull('revoked_at')
            ->when($organization !== null, fn ($query) => $query->where('organization_id', '!=', $organization->id))
            ->exists();

        if ($hasOtherOrgRole) {
            return 'This email already belongs to another organization.';
        }

        $hasOtherOrgMembership = OrganizationMembership::query()
            ->where('user_id', $existingUser->id)
            ->where('status', MembershipStatus::ACTIVE)
            ->when($organization !== null, fn ($query) => $query->where('organization_id', '!=', $organization->id))
            ->exists();

        if ($hasOtherOrgMembership) {
            return 'This email already belongs to an active member of another organization.';
        }

        if ($organization !== null) {
            $alreadyAdminHere = OrganizationRoleAssignment::query()
                ->where('organization_id', $organization->id)
                ->where('user_id', $existingUser->id)
                ->whereNull('revoked_at')
                ->whereIn('role', OrganizationRole::administrativeRoles())
                ->exists();

            if ($alreadyAdminHere) {
                return 'This email is already assigned to a portal user in this organization.';
            }

            $existingMembership = $this->memberships->findFor($organization->id, $existingUser->id);
            if ($existingMembership !== null && $existingMembership->status !== MembershipStatus::ACTIVE) {
                return 'This user has an inactive or suspended membership in this organization and cannot be granted portal access until restored.';
            }
        }

        return null;
    }

    /**
     * Synchronizes an organization's administrative portal users with the submitted rows.
     * Returns true when any user, credential, status, or role assignment actually changed.
     *
     * @param  list<array{
     *     user_id?: ?int,
     *     name: string,
     *     email: string,
     *     role: string,
     *     password?: ?string,
     *     is_disabled?: bool,
     * }>  $submittedUsers
     */
    public function sync(Organization $organization, array $submittedUsers, ?User $actor = null): bool
    {
        return DB::transaction(function () use ($organization, $submittedUsers, $actor): bool {
            $existingByUser = $this->activeAdminAssignmentsFor($organization)->groupBy('user_id');
            $keptUserIds = [];
            $changed = false;

            foreach ($submittedUsers as $row) {
                $userId = isset($row['user_id']) && $row['user_id'] !== '' ? (int) $row['user_id'] : null;
                $name = trim((string) $row['name']);
                $email = Str::lower(trim((string) $row['email']));
                $role = OrganizationRole::from((string) $row['role']);
                $password = isset($row['password']) && $row['password'] !== '' ? (string) $row['password'] : null;
                $isDisabled = (bool) ($row['is_disabled'] ?? false);

                if ($userId !== null && $existingByUser->has($userId)) {
                    $keptUserIds[] = $userId;
                    if ($this->updateExistingPortalUser(
                        organization: $organization,
                        assignments: $existingByUser->get($userId),
                        name: $name,
                        email: $email,
                        role: $role,
                        password: $password,
                        isDisabled: $isDisabled,
                        actor: $actor,
                    )) {
                        $changed = true;
                    }

                    continue;
                }

                $this->createPortalUser(
                    organization: $organization,
                    name: $name,
                    email: $email,
                    role: $role,
                    password: $password,
                    isDisabled: $isDisabled,
                    actor: $actor,
                );
                $changed = true;
            }

            // Revoke administrative portal roles for any user removed from the form.
            foreach ($existingByUser as $existingUserId => $assignments) {
                if (in_array((int) $existingUserId, $keptUserIds, true)) {
                    continue;
                }

                /** @var OrganizationRoleAssignment $assignment */
                foreach ($assignments as $assignment) {
                    $this->roleAssignments->revoke($assignment);

                    $this->audit->record(
                        action: AuditAction::ORGANIZATION_ROLE_REVOKED,
                        organization: $organization,
                        target: $assignment,
                        metadata: [
                            'user_id' => $assignment->user_id,
                            'role' => $assignment->role->value,
                            'reason' => 'Removed from organization portal contacts in Admin Dashboard',
                        ],
                        actor: $actor,
                    );
                }

                $account = $this->accounts->findByUserId((int) $existingUserId);
                if ($account !== null) {
                    $this->accounts->revokeTokens($account);
                }

                $changed = true;
            }

            return $changed;
        });
    }

    private function createPortalUser(
        Organization $organization,
        string $name,
        string $email,
        OrganizationRole $role,
        ?string $password,
        bool $isDisabled,
        ?User $actor,
    ): void {
        if ($conflict = $this->emailConflictMessage($email, $organization)) {
            throw new OrganizationActionException($conflict, 422);
        }

        if ($password === null) {
            throw new OrganizationActionException('A password is required for each new Corporate Portal user.', 422);
        }

        $user = $this->accounts->findUserByEmail($email);

        if ($user === null) {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                // Random unguessable mobile password: dashboard login strictly uses organization_dashboard_accounts.password.
                'password' => Str::random(64),
                'status' => 'not_ready',
            ]);
        } elseif ((string) $user->name !== $name) {
            $user->forceFill(['name' => $name])->save();
        }

        $account = $this->accounts->firstOrCreateForUser($user);

        if ($account === null) {
            throw new OrganizationActionException('This email is already registered as a Corporate Portal login for another user.', 422);
        }

        $this->accounts->setPassword($account, $password);
        $this->resetCodes->deleteForAccount($account->id);

        if ($isDisabled) {
            $account->forceFill(['disabled_at' => now()])->save();
        } elseif ($account->isDisabled()) {
            $account->forceFill(['disabled_at' => null])->save();
        }

        $assignment = $this->roleAssignments->create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => $role,
            'assigned_by' => $actor?->id,
            'assigned_at' => now(),
        ]);

        $this->audit->record(
            action: AuditAction::ORGANIZATION_ROLE_ASSIGNED,
            organization: $organization,
            target: $assignment,
            metadata: [
                'user_id' => $user->id,
                'role' => $role->value,
            ],
            actor: $actor,
        );

        $this->audit->record(
            action: AuditAction::DASHBOARD_PASSWORD_SET,
            organization: $organization,
            target: $account,
            metadata: ['user_id' => $user->id],
            actor: $actor,
        );
    }

    /**
     * @param  Collection<int, OrganizationRoleAssignment>  $assignments
     */
    private function updateExistingPortalUser(
        Organization $organization,
        Collection $assignments,
        string $name,
        string $email,
        OrganizationRole $role,
        ?string $password,
        bool $isDisabled,
        ?User $actor,
    ): bool {
        /** @var OrganizationRoleAssignment $first */
        $first = $assignments->first();
        $user = $first->user ?? User::query()->findOrFail($first->user_id);

        if ($conflict = $this->emailConflictMessage($email, $organization, (int) $user->id)) {
            throw new OrganizationActionException($conflict, 422);
        }

        $changed = false;
        $shouldRevokeTokens = false;

        $account = $this->accounts->findByUserId((int) $user->id);
        if ($account === null) {
            $account = $this->accounts->firstOrCreateForUser($user);
            if ($account === null) {
                throw new OrganizationActionException('This email is already registered as a Corporate Portal login for another user.', 422);
            }
            $changed = true;
        }

        if ((string) $user->name !== $name) {
            $user->forceFill(['name' => $name])->save();
            $changed = true;
        }

        if (Str::lower((string) $user->email) !== $email || Str::lower((string) $account->email) !== $email) {
            $user->forceFill(['email' => $email])->save();
            $account->forceFill(['email' => $email])->save();
            $shouldRevokeTokens = true;
            $changed = true;
        }

        $hasTargetRole = false;
        foreach ($assignments as $assignment) {
            if ($assignment->role === $role && ! $hasTargetRole) {
                $hasTargetRole = true;

                continue;
            }

            $this->roleAssignments->revoke($assignment);
            $this->audit->record(
                action: AuditAction::ORGANIZATION_ROLE_REVOKED,
                organization: $organization,
                target: $assignment,
                metadata: [
                    'user_id' => $user->id,
                    'role' => $assignment->role->value,
                    'reason' => 'Role updated in Admin Dashboard',
                ],
                actor: $actor,
            );
            $changed = true;
        }

        if (! $hasTargetRole) {
            $newAssignment = $this->roleAssignments->create([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'role' => $role,
                'assigned_by' => $actor?->id,
                'assigned_at' => now(),
            ]);

            $this->audit->record(
                action: AuditAction::ORGANIZATION_ROLE_ASSIGNED,
                organization: $organization,
                target: $newAssignment,
                metadata: [
                    'user_id' => $user->id,
                    'role' => $role->value,
                ],
                actor: $actor,
            );
            $changed = true;
        }

        if ($password !== null) {
            $wasSetup = ! $account->hasPassword();
            $this->accounts->setPassword($account, $password);
            $this->resetCodes->deleteForAccount($account->id);
            $shouldRevokeTokens = true;
            $changed = true;

            $this->audit->record(
                action: $wasSetup ? AuditAction::DASHBOARD_PASSWORD_SET : AuditAction::DASHBOARD_PASSWORD_RESET,
                organization: $organization,
                target: $account,
                metadata: ['user_id' => $user->id],
                actor: $actor,
            );
        }

        if ($isDisabled && ! $account->isDisabled()) {
            $account->forceFill(['disabled_at' => now()])->save();
            $shouldRevokeTokens = true;
            $changed = true;
        } elseif (! $isDisabled && $account->isDisabled()) {
            $account->forceFill(['disabled_at' => null])->save();
            $changed = true;
        }

        if ($shouldRevokeTokens) {
            $this->accounts->revokeTokens($account);
        }

        return $changed;
    }

    /**
     * @return Collection<int, OrganizationRoleAssignment>
     */
    private function activeAdminAssignmentsFor(Organization $organization): Collection
    {
        return OrganizationRoleAssignment::query()
            ->with(['user:id,name,email', 'user.organizationDashboardAccount'])
            ->where('organization_id', $organization->id)
            ->whereNull('revoked_at')
            ->whereIn('role', OrganizationRole::administrativeRoles())
            ->orderBy('id')
            ->get();
    }
}
