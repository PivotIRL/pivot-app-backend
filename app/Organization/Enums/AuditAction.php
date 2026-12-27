<?php

namespace App\Organization\Enums;

/**
 * Actions written to organization_audit_logs. Later phases add their own cases here.
 */
enum AuditAction: string
{
    case PIVOT_ROLE_GRANTED = 'pivot_role.granted';
    case PIVOT_ROLE_REVOKED = 'pivot_role.revoked';

    case ORGANIZATION_ROLE_ASSIGNED = 'organization_role.assigned';
    case ORGANIZATION_ROLE_REVOKED = 'organization_role.revoked';

    case ORGANIZATION_SUSPENDED = 'organization.suspended';
    case ORGANIZATION_REACTIVATED = 'organization.reactivated';
    case ORGANIZATION_REMOVED = 'organization.removed';
    case ORGANIZATION_CREATED = 'organization.created';
    case ORGANIZATION_UPDATED = 'organization.updated';
    case ORGANIZATION_CONTRACT_RENEWED = 'organization.contract_renewed';
    case ORGANIZATION_CONTRACT_ACTIVATED = 'organization.contract_activated';
    case ORGANIZATION_MEMBERSHIPS_RESTORED = 'organization.memberships_restored';
    case ORGANIZATION_CONTRACT_EXPIRED = 'organization.contract_expired';
    case ORGANIZATION_ENTITLEMENTS_UPDATED = 'organization.entitlements_updated';
    case ORGANIZATION_CATEGORIES_UPDATED = 'organization.categories_updated';
    case ORGANIZATION_FOCUS_CATEGORIES_UPDATED = 'organization.focus_categories_updated';

    case ORGANIZATION_DOMAIN_ADDED = 'organization_domain.added';
    case ORGANIZATION_DOMAIN_VERIFIED = 'organization_domain.verified';
    case ORGANIZATION_DOMAIN_SET_PRIMARY = 'organization_domain.set_primary';
    case ORGANIZATION_DOMAIN_REMOVED = 'organization_domain.removed';

    case ORGANIZATION_CODE_CREATED = 'organization_code.created';
    case ORGANIZATION_CODE_DEACTIVATED = 'organization_code.deactivated';

    case MEMBERSHIP_ACTIVATED = 'organization_membership.activated';
    case MEMBERSHIP_SUSPENDED = 'organization_membership.suspended';
    case MEMBERSHIP_DEACTIVATED = 'organization_membership.deactivated';
    case MEMBERSHIPS_RELEASED = 'organization_membership.released';
    case MEMBERSHIP_REMOVED = 'organization_membership.removed';
    case MEMBER_PROFILE_UPDATED = 'organization_membership.profile_updated';
    // No longer written; kept so existing audit rows still load.
    case MEMBER_INVITATION_LINK_SENT = 'organization_membership.invitation_link_sent';

    case INVITATION_CREATED = 'organization_invitation.created';
    case INVITATION_ACCEPTED = 'organization_invitation.accepted';
    case INVITATION_DECLINED = 'organization_invitation.declined';
    case INVITATION_REVOKED = 'organization_invitation.revoked';

    case SEATS_RECONCILED = 'organization.seats_reconciled';

    case ORGANIZATION_EVENT_CREATED = 'organization_event.created';
    case ORGANIZATION_EVENT_UPDATED = 'organization_event.updated';
    case ORGANIZATION_EVENT_CANCELLED = 'organization_event.cancelled';
    case ORGANIZATION_EVENT_DELETED = 'organization_event.deleted';
    case ORGANIZATION_WORKSHOP_CREATED = 'organization_workshop.created';
    case ORGANIZATION_WORKSHOP_UPDATED = 'organization_workshop.updated';
    case ORGANIZATION_WORKSHOP_CANCELLED = 'organization_workshop.cancelled';
    case ORGANIZATION_WORKSHOP_DELETED = 'organization_workshop.deleted';

    case ORGANIZATION_TEAM_CREATED = 'organization_team.created';
    case ORGANIZATION_TEAM_UPDATED = 'organization_team.updated';
    case ORGANIZATION_TEAM_DELETED = 'organization_team.deleted';
    case ORGANIZATION_TEAM_MEMBER_ADDED = 'organization_team.member_added';
    case ORGANIZATION_TEAM_MEMBER_ROLE_UPDATED = 'organization_team.member_role_updated';
    case ORGANIZATION_TEAM_MEMBER_REMOVED = 'organization_team.member_removed';

    case TEAM_FOCUS_SESSION_STARTED = 'organization_team_focus_session.started';
    case TEAM_FOCUS_SESSION_PHASE_CHANGED = 'organization_team_focus_session.phase_changed';
    case TEAM_FOCUS_SESSION_COMPLETED = 'organization_team_focus_session.completed';
    case TEAM_FOCUS_SESSION_CANCELLED = 'organization_team_focus_session.cancelled';
    case TEAM_FOCUS_URGENT_CONTACT_REASSIGNED = 'organization_team_focus_session.urgent_contact_reassigned';

    case TENANT_ACCESS_DENIED = 'tenant.access_denied';

    case DASHBOARD_LOGIN = 'organization_dashboard.login';
    case DASHBOARD_LOGIN_DENIED = 'organization_dashboard.login_denied';
    case DASHBOARD_LOGOUT = 'organization_dashboard.logout';
    case DASHBOARD_PASSWORD_SET = 'organization_dashboard.password_set';
    case DASHBOARD_PASSWORD_RESET = 'organization_dashboard.password_reset';
    case DASHBOARD_RESET_CODE_SENT = 'organization_dashboard.reset_code_sent';
    case DASHBOARD_RESET_CODE_LOCKED = 'organization_dashboard.reset_code_locked';
    // First-time dashboard sign-in details (email and generated password) were accepted by the mailer.
    case SIGN_IN_DETAILS_SENT = 'organization_dashboard.sign_in_details_sent';
}
