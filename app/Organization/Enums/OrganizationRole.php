<?php

namespace App\Organization\Enums;

use App\Organization\Enums\OrganizationPermission as Permission;

enum OrganizationRole: string
{
    case ORG_OWNER = 'ORG_OWNER';
    case ORG_ADMIN = 'ORG_ADMIN';
    case ORG_ANALYST = 'ORG_ANALYST';
    case ORG_MEMBER = 'ORG_MEMBER';

    /**
     * Delegated permissions inside the role's own organization.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        $administration = [
            Permission::ORGANIZATION_VIEW,
            Permission::ORGANIZATION_UPDATE_SETTINGS,
            Permission::MEMBERS_VIEW,
            Permission::MEMBERS_MANAGE,
            Permission::INVITATIONS_MANAGE,
            Permission::DOMAINS_MANAGE,
            Permission::CODES_MANAGE,
            Permission::ROLES_VIEW,
            Permission::ROLES_MANAGE,
            Permission::EVENTS_VIEW,
            Permission::EVENTS_MANAGE,
            Permission::WORKSHOPS_VIEW,
            Permission::WORKSHOPS_MANAGE,
            Permission::NOTICES_VIEW,
            Permission::NOTICES_MANAGE,
            Permission::TEAMS_VIEW,
            Permission::TEAMS_MANAGE,
            Permission::FOCUS_SESSIONS_VIEW,
            Permission::FOCUS_SESSIONS_MANAGE,
            Permission::REPORTS_VIEW,
            Permission::AUDIT_LOGS_VIEW,
        ];

        return match ($this) {
            // The account owner alone manages reporting settings: creating and locking baselines.
            self::ORG_OWNER => [...$administration, Permission::ORGANIZATION_MANAGE_REPORTING_SETTINGS],
            self::ORG_ADMIN => $administration,
            // Read only: reports, plus the published workshops list (events are readable through organization.view).
            self::ORG_ANALYST => [Permission::ORGANIZATION_VIEW, Permission::WORKSHOPS_VIEW, Permission::REPORTS_VIEW],
            // Read only, and only for a member who holds no dashboard role here (see OrganizationAccessService).
            self::ORG_MEMBER => [
                Permission::EVENTS_VIEW,
                Permission::WORKSHOPS_VIEW,
                Permission::NOTICES_VIEW,
                Permission::TEAMS_VIEW,
                Permission::FOCUS_SESSIONS_VIEW,
                Permission::REPORTS_VIEW,
            ],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::ORG_OWNER => 'Owner',
            self::ORG_ADMIN => 'Admin',
            self::ORG_ANALYST => 'Analyst',
            self::ORG_MEMBER => 'Member',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ORG_OWNER => "The customer's account owner. Full administration of their own organization; can assign Admin, Analyst and Member roles.",
            self::ORG_ADMIN => 'Day-to-day administrator. Same permissions as the Owner except managing reporting settings, and can only assign Analyst and Member roles.',
            self::ORG_ANALYST => 'Customer staff who only need reports. Can view the organization and its reports.',
            self::ORG_MEMBER => 'An employee using the mobile app. Can view published events, workshops and notices and the aggregate reports; cannot change or export anything.',
        };
    }

    /**
     * Whether the role gives any Organization Dashboard access. Every role does now; ORG_MEMBER only reads
     * events, workshops and notices.
     */
    public function canAccessDashboard(): bool
    {
        return $this->permissions() !== [];
    }

    public function grants(Permission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /**
     * Higher rank wins. A role can only assign or revoke roles ranked below it.
     */
    public function rank(): int
    {
        return match ($this) {
            self::ORG_OWNER => 40,
            self::ORG_ADMIN => 30,
            self::ORG_ANALYST => 20,
            self::ORG_MEMBER => 10,
        };
    }

    public function outranks(self $other): bool
    {
        return $this->rank() > $other->rank();
    }

    /**
     * Roles that administer the organization in the dashboard. ORG_MEMBER is not one of them: an active
     * member only gets read-only access to events, workshops and notices.
     */
    public function isAdministrative(): bool
    {
        return $this !== self::ORG_MEMBER;
    }

    /**
     * @return list<self>
     */
    public static function administrativeRoles(): array
    {
        return array_values(array_filter(self::cases(), fn (self $role) => $role->isAdministrative()));
    }
}
