<?php

namespace App\Organization\Services;

use App\Models\User;
use App\Organization\Enums\AuditAction;
use App\Organization\Enums\OrganizationDomainStatus;
use App\Organization\Exceptions\OrganizationActionException;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDomain;
use App\Organization\Repositories\Contracts\OrganizationDomainRepositoryInterface;
use App\Organization\Support\OrganizationDomainRules;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrganizationDomainService
{
    public function __construct(
        protected OrganizationDomainRepositoryInterface $domains,
        protected AuditLogger $audit,
        protected OrganizationDomainVerifier $verifier,
    ) {}

    /** @return Collection<int, OrganizationDomain> */
    public function list(Organization $organization): Collection
    {
        return $this->domains->listFor($organization);
    }

    /**
     * @param  User|null  $actor  Null when a Pivot Admin Dashboard admin acts; the audit log records the admin.
     */
    public function add(Organization $organization, array $data, ?User $actor = null): OrganizationDomain
    {
        $data['domain'] = OrganizationDomainRules::normalize($data['domain']);

        return DB::transaction(function () use ($organization, $data, $actor) {
            $domain = $this->domains->create($organization, [
                ...$data,
                'status' => OrganizationDomainStatus::PENDING->value,
                'verified_at' => null,
                'verification_token' => 'pivot-domain-verification='.Str::random(48),
            ]);

            $this->audit->record(
                action: AuditAction::ORGANIZATION_DOMAIN_ADDED,
                organization: $organization,
                target: $domain,
                metadata: [
                    'domain' => $domain->domain,
                    'include_subdomains' => $domain->include_subdomains,
                ],
                actor: $actor,
            );

            return $domain;
        });
    }

    public function verify(OrganizationDomain $domain, ?User $actor = null): OrganizationDomain
    {
        if ($domain->status === OrganizationDomainStatus::VERIFIED) {
            throw OrganizationActionException::domainAlreadyVerified();
        }

        if ($this->domains->isVerifiedByAnotherOrganization($domain)) {
            throw OrganizationActionException::domainVerifiedByAnotherOrganization();
        }

        if (! $this->verifier->hasVerificationRecord($domain)) {
            throw OrganizationActionException::domainVerificationFailed();
        }

        return $this->markVerified($domain, 'dns_txt', $actor);
    }

    /**
     * Manual verification by a Pivot Admin Dashboard administrator (no DNS TXT lookup required).
     * Never exposed on the self-service Organization API.
     */
    public function verifyManually(OrganizationDomain $domain, ?User $actor = null): OrganizationDomain
    {
        if ($domain->status === OrganizationDomainStatus::VERIFIED) {
            throw OrganizationActionException::domainAlreadyVerified();
        }

        if ($this->domains->isVerifiedByAnotherOrganization($domain)) {
            throw OrganizationActionException::domainVerifiedByAnotherOrganization();
        }

        return $this->markVerified($domain, 'manual', $actor);
    }

    public function makePrimary(OrganizationDomain $domain, ?User $actor = null): OrganizationDomain
    {
        if ($domain->status !== OrganizationDomainStatus::VERIFIED) {
            throw OrganizationActionException::domainMustBeVerified();
        }

        return DB::transaction(function () use ($domain, $actor) {
            $domain = $this->domains->makePrimary($domain);

            $this->audit->record(
                action: AuditAction::ORGANIZATION_DOMAIN_SET_PRIMARY,
                organization: $domain->organization,
                target: $domain,
                metadata: ['domain' => $domain->domain],
                actor: $actor,
            );

            return $domain;
        });
    }

    public function remove(OrganizationDomain $domain, ?User $actor = null): void
    {
        DB::transaction(function () use ($domain, $actor) {
            $organization = $domain->organization;
            $domainName = $domain->domain;
            $this->domains->delete($domain);

            $this->audit->record(
                action: AuditAction::ORGANIZATION_DOMAIN_REMOVED,
                organization: $organization,
                target: $domain,
                metadata: ['domain' => $domainName],
                actor: $actor,
            );
        });
    }

    private function markVerified(OrganizationDomain $domain, string $method, ?User $actor): OrganizationDomain
    {
        return DB::transaction(function () use ($domain, $method, $actor) {
            try {
                $domain->update([
                    'status' => OrganizationDomainStatus::VERIFIED->value,
                    'verification_method' => $method,
                    'verified_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                // Another organization verified the same domain at the same moment.
                throw OrganizationActionException::domainVerifiedByAnotherOrganization();
            }

            $this->audit->record(
                action: AuditAction::ORGANIZATION_DOMAIN_VERIFIED,
                organization: $domain->organization,
                target: $domain,
                metadata: ['domain' => $domain->domain, 'verification_method' => $method],
                actor: $actor,
            );

            $this->removeCompetingClaims($domain, $actor);

            return $domain->refresh();
        });
    }

    // The verified owner wins: other organizations' pending claims for this domain are removed.
    private function removeCompetingClaims(OrganizationDomain $verified, ?User $actor): void
    {
        foreach ($this->domains->competingClaims($verified) as $claim) {
            $this->domains->delete($claim);

            $this->audit->record(
                action: AuditAction::ORGANIZATION_DOMAIN_REMOVED,
                organization: $claim->organization_id,
                target: $claim,
                metadata: ['domain' => $claim->domain, 'reason' => 'verified_by_another_organization'],
                actor: $actor,
            );
        }
    }
}
