<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreAdminOrganizationRequest;
use App\Http\Requests\Admin\UpdateAdminOrganizationRequest;
use App\Models\Hobby;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationCategoryScope;
use App\Organization\Enums\OrganizationDomainStatus;
use App\Organization\Enums\OrganizationRole;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Enums\OrganizationType;
use App\Organization\Enums\Package;
use App\Organization\Exceptions\OrganizationActionException;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationDomain;
use App\Organization\Services\AdminOrganizationPortalUserService;
use App\Organization\Services\OrganizationCategoryService;
use App\Organization\Services\OrganizationControlService;
use App\Organization\Services\OrganizationDomainService;
use App\Organization\Services\OrganizationService;
use App\Organization\Support\OrganizationDomainRules;
use BackedEnum;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin Dashboard management of Corporate organizations.
 * All business rules (contracts, entitlements, seats, audit) stay in the Organization services.
 * Access is limited by the manage-organizations gate on the route group.
 */
class OrganizationController extends Controller
{
    public function __construct(
        protected OrganizationService $organizations,
        protected OrganizationControlService $control,
        protected OrganizationCategoryService $organizationCategories,
        protected AdminOrganizationPortalUserService $portalUsers,
        protected OrganizationDomainService $domains,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(OrganizationStatus::class)],
        ]);

        $organizations = Organization::query()
            ->withCount(['memberships as active_members_count' => fn ($query) => $query->where('status', MembershipStatus::ACTIVE)])
            ->when($filters['search'] ?? null, function ($query, string $search) {
                $term = '%'.mb_strtolower($search).'%';
                $query->where(fn ($query) => $query
                    ->whereRaw('LOWER(name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(slug) LIKE ?', [$term]));
            })
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('admin.organizations.index', [
            'organizations' => $organizations,
            'statuses' => OrganizationStatus::cases(),
        ]);
    }

    public function create(): View
    {
        return view('admin.organizations.create', [
            'organization' => new Organization(['timezone' => 'UTC']),
            'portalUsers' => collect(),
            ...$this->formOptions(),
        ]);
    }

    public function store(StoreAdminOrganizationRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $portalUsers = $validated['portal_users'] ?? [];
        $initialDomains = $request->parsedInitialDomains();
        $includeSubdomains = $request->boolean('initial_domains_include_subdomains');
        $verifyDomains = $request->has('initial_domains_verify')
            ? $request->boolean('initial_domains_verify')
            : true;
        unset(
            $validated['portal_users'],
            $validated['initial_domains'],
            $validated['initial_domains_include_subdomains'],
            $validated['initial_domains_verify'],
        );

        try {
            // No User actor: the audit log records the signed-in admin (actor_type "admin").
            $organization = DB::transaction(function () use ($validated, $portalUsers, $initialDomains, $includeSubdomains, $verifyDomains): Organization {
                $organization = $this->organizations->create($validated);
                $this->portalUsers->sync($organization, $portalUsers);

                foreach ($initialDomains as $index => $domainName) {
                    $created = $this->domains->add($organization, [
                        'domain' => $domainName,
                        'include_subdomains' => $includeSubdomains,
                    ]);

                    if ($verifyDomains) {
                        $created = $this->domains->verifyManually($created);
                        if ($index === 0) {
                            $this->domains->makePrimary($created);
                        }
                    }
                }

                return $organization;
            });
        } catch (OrganizationActionException $e) {
            return back()->withInput()->withErrors(['organization' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.organizations.show', $organization)
            ->with('success', "Organization \"{$organization->name}\" created successfully.");
    }

    public function show(Organization $organization): View
    {
        $organization->loadCount([
            'memberships as active_members_count' => fn ($query) => $query->where('status', MembershipStatus::ACTIVE),
            'memberships as total_members_count',
            'redemptionCodes',
            'invitations as pending_invitations_count' => fn ($query) => $query->where('status', 'pending'),
            'roleAssignments as active_role_assignments_count' => fn ($query) => $query->whereNull('revoked_at'),
        ]);
        $organization->load([
            'entitlements' => fn ($query) => $query->orderBy('feature_key'),
            'domains' => fn ($query) => $query->orderByDesc('is_primary')->orderBy('domain'),
            'creator:id,name,email',
        ]);

        $allCategories = Hobby::query()
            ->withCount('activities')
            ->orderByDesc('active')
            ->orderBy('name')
            ->get();

        return view('admin.organizations.show', [
            'organization' => $organization,
            'contracts' => $this->organizations->contractsFor($organization),
            'portalUsers' => $this->portalUsers->listFor($organization),
            'auditLogs' => $organization->auditLogs()->with('actor:id,name,email')->latest('id')->limit(10)->get(),
            'allCategories' => $allCategories,
            'focusReadyCounts' => $this->organizationCategories->focusReadyCountsByHobbyId(),
            'assignedAppCategoryIds' => $this->organizationCategories->selectedHobbyIdsForAdmin($organization, OrganizationCategoryScope::APP),
            'assignedFocusCategoryIds' => $this->organizationCategories->selectedHobbyIdsForAdmin($organization, OrganizationCategoryScope::FOCUS_SESSION),
            'appCategoriesConfigured' => (bool) $organization->app_categories_configured,
            'focusCategoriesConfigured' => (bool) $organization->focus_categories_configured,
        ]);
    }

    public function updateCategories(Request $request, Organization $organization): RedirectResponse
    {
        if ($request->boolean('reset_to_default')) {
            $this->organizationCategories->resetToDefault($organization, OrganizationCategoryScope::APP);

            return redirect()
                ->route('admin.organizations.show', $organization)
                ->with('success', "Assigned categories for \"{$organization->name}\" reset to all public categories.");
        }

        $validated = $request->validate([
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => ['integer', 'distinct', 'exists:hobbies,id'],
        ]);

        $this->organizationCategories->syncForOrganization(
            $organization,
            OrganizationCategoryScope::APP,
            $validated['category_ids'] ?? [],
        );

        return redirect()
            ->route('admin.organizations.show', $organization)
            ->with('success', "Assigned categories updated for \"{$organization->name}\".");
    }

    public function updateFocusCategories(Request $request, Organization $organization): RedirectResponse
    {
        if ($request->boolean('reset_to_default')) {
            $this->organizationCategories->resetToDefault($organization, OrganizationCategoryScope::FOCUS_SESSION);

            return redirect()
                ->route('admin.organizations.show', $organization)
                ->with('success', "Focus session categories for \"{$organization->name}\" reset to all public categories.");
        }

        $validated = $request->validate([
            'focus_category_ids' => ['nullable', 'array'],
            'focus_category_ids.*' => ['integer', 'distinct', 'exists:hobbies,id'],
        ]);

        $this->organizationCategories->syncForOrganization(
            $organization,
            OrganizationCategoryScope::FOCUS_SESSION,
            $validated['focus_category_ids'] ?? [],
        );

        return redirect()
            ->route('admin.organizations.show', $organization)
            ->with('success', "Focus session challenge categories updated for \"{$organization->name}\".");
    }

    public function storeDomain(Request $request, Organization $organization): RedirectResponse
    {
        $rawInput = (string) $request->input('domain', '');
        $parts = preg_split('/[\s,;]+/', $rawInput, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $domains = array_values(array_unique(array_map(
            static fn (string $part): string => OrganizationDomainRules::normalize($part),
            $parts,
        )));

        if ($domains === []) {
            return redirect()->to(route('admin.organizations.show', $organization).'#domains')
                ->withInput()
                ->withErrors(['domain' => 'Enter at least one domain, for example digitrends.pk or digitrends.co.']);
        }

        $existingOnOrg = $organization->domains()->pluck('domain')->all();

        foreach ($domains as $domainName) {
            if (! OrganizationDomainRules::isValidFormat($domainName)) {
                return redirect()->to(route('admin.organizations.show', $organization).'#domains')
                    ->withInput()
                    ->withErrors(['domain' => "Invalid domain format: \"{$domainName}\". Enter hostnames like digitrends.pk or digitrends.co."]);
            }

            if (OrganizationDomainRules::isPersonalDomain($domainName)) {
                return redirect()->to(route('admin.organizations.show', $organization).'#domains')
                    ->withInput()
                    ->withErrors(['domain' => "Personal email providers cannot be used as an organization domain (\"{$domainName}\")."]);
            }

            if (in_array($domainName, $existingOnOrg, true)) {
                return redirect()->to(route('admin.organizations.show', $organization).'#domains')
                    ->withInput()
                    ->withErrors(['domain' => "The domain \"{$domainName}\" is already added to this organization."]);
            }

            $verifiedElsewhere = OrganizationDomain::query()
                ->where('domain', $domainName)
                ->where('organization_id', '!=', $organization->id)
                ->where('status', OrganizationDomainStatus::VERIFIED)
                ->exists();

            if ($verifiedElsewhere) {
                return redirect()->to(route('admin.organizations.show', $organization).'#domains')
                    ->withInput()
                    ->withErrors(['domain' => "The domain \"{$domainName}\" is already verified by another organization."]);
            }
        }

        $includeSubdomains = $request->boolean('include_subdomains');
        $verifyImmediately = $request->boolean('verify_immediately');

        try {
            DB::transaction(function () use ($organization, $domains, $includeSubdomains, $verifyImmediately): void {
                $hasPrimary = $organization->domains()->where('is_primary', true)->exists();

                foreach ($domains as $domainName) {
                    $created = $this->domains->add($organization, [
                        'domain' => $domainName,
                        'include_subdomains' => $includeSubdomains,
                    ]);

                    if ($verifyImmediately) {
                        $created = $this->domains->verifyManually($created);
                        if (! $hasPrimary) {
                            $this->domains->makePrimary($created);
                            $hasPrimary = true;
                        }
                    }
                }
            });
        } catch (OrganizationActionException $e) {
            return redirect()->to(route('admin.organizations.show', $organization).'#domains')
                ->withInput()
                ->withErrors(['domain' => $e->getMessage()]);
        }

        $label = count($domains) === 1
            ? "Domain \"{$domains[0]}\" added"
            : count($domains).' domains added';

        return redirect()->to(route('admin.organizations.show', $organization).'#domains')
            ->with('success', $label.($verifyImmediately ? ' and verified.' : ' (pending verification).'));
    }

    public function verifyDomain(Organization $organization, OrganizationDomain $domain): RedirectResponse
    {
        try {
            DB::transaction(function () use ($organization, $domain): void {
                $hasPrimary = $organization->domains()->where('is_primary', true)->exists();
                $verified = $this->domains->verifyManually($domain);

                if (! $hasPrimary) {
                    $this->domains->makePrimary($verified);
                }
            });
        } catch (OrganizationActionException $e) {
            return redirect()->to(route('admin.organizations.show', $organization).'#domains')
                ->withErrors(['domain' => $e->getMessage()]);
        }

        return redirect()->to(route('admin.organizations.show', $organization).'#domains')
            ->with('success', "Domain \"{$domain->domain}\" verified.");
    }

    public function makePrimaryDomain(Organization $organization, OrganizationDomain $domain): RedirectResponse
    {
        try {
            $this->domains->makePrimary($domain);
        } catch (OrganizationActionException $e) {
            return redirect()->to(route('admin.organizations.show', $organization).'#domains')
                ->withErrors(['domain' => $e->getMessage()]);
        }

        return redirect()->to(route('admin.organizations.show', $organization).'#domains')
            ->with('success', "Domain \"{$domain->domain}\" set as primary.");
    }

    public function destroyDomain(Organization $organization, OrganizationDomain $domain): RedirectResponse
    {
        $domainName = $domain->domain;
        $this->domains->remove($domain);

        return redirect()->to(route('admin.organizations.show', $organization).'#domains')
            ->with('success', "Domain \"{$domainName}\" removed.");
    }

    public function edit(Organization $organization): View
    {
        $organization->load(['entitlements' => fn ($query) => $query->orderBy('feature_key')]);

        return view('admin.organizations.edit', [
            'organization' => $organization,
            'portalUsers' => $this->portalUsers->listFor($organization),
            ...$this->formOptions(),
        ]);
    }

    public function update(UpdateAdminOrganizationRequest $request, Organization $organization): RedirectResponse
    {
        $validated = $request->validated();
        $syncPortalUsers = array_key_exists('portal_users', $validated) || $request->boolean('portal_users_submitted');
        $portalUsers = $validated['portal_users'] ?? [];
        unset($validated['portal_users'], $validated['portal_users_submitted']);

        $changes = $this->changedFields($organization, $validated);

        if ($changes === [] && ! $syncPortalUsers) {
            return redirect()
                ->route('admin.organizations.show', $organization)
                ->with('success', 'No changes were made.');
        }

        try {
            $portalUsersChanged = false;

            $organization = DB::transaction(function () use ($organization, $changes, $syncPortalUsers, $portalUsers, &$portalUsersChanged): Organization {
                if ($changes !== []) {
                    $organization = $this->organizations->update($organization, $changes);
                } elseif ($organization->status === OrganizationStatus::EXPIRED) {
                    throw OrganizationActionException::invalidStatusTransition($organization->status, 'edited; use contract renewal');
                }

                if ($syncPortalUsers) {
                    $portalUsersChanged = $this->portalUsers->sync($organization, $portalUsers);
                }

                return $organization;
            });
        } catch (OrganizationActionException $e) {
            return back()->withInput()->withErrors(['organization' => $e->getMessage()]);
        }

        if ($changes === [] && ! $portalUsersChanged) {
            return redirect()
                ->route('admin.organizations.show', $organization)
                ->with('success', 'No changes were made.');
        }

        return redirect()
            ->route('admin.organizations.show', $organization)
            ->with('success', "Organization \"{$organization->name}\" updated successfully.");
    }

    public function destroy(Request $request, Organization $organization): RedirectResponse
    {
        $validated = $request->validateWithBag('deleteOrganization', [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'confirm_name' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($organization) {
                if ($value !== $organization->name) {
                    $fail('Type the organization name exactly as shown to confirm.');
                }
            }],
        ], [], [
            'reason' => 'deletion reason',
            'confirm_name' => 'organization name',
        ]);

        $name = $organization->name;
        // Soft delete, release every seat and write the audit entries, all in one transaction.
        $this->control->remove($organization, null, trim($validated['reason']));

        return redirect()
            ->route('admin.organizations.index')
            ->with('success', "Organization \"{$name}\" was deleted and its member seats were released.");
    }

    private function formOptions(): array
    {
        return [
            'types' => OrganizationType::cases(),
            'packages' => Package::cases(),
            'timezones' => \DateTimeZone::listIdentifiers(),
            'portalRoles' => OrganizationRole::administrativeRoles(),
        ];
    }

    /**
     * Keeps only the fields whose values really differ, so saving an unchanged form
     * does not touch the contract or recalculate the organization status.
     */
    private function changedFields(Organization $organization, array $validated): array
    {
        $changes = [];

        foreach ($validated as $field => $value) {
            $current = match ($field) {
                'entitlements' => $organization->entitlements()->orderBy('feature_key')->get()
                    ->map(fn ($entitlement) => ['feature_key' => $entitlement->feature_key, 'value_json' => $entitlement->value_json])
                    ->all(),
                default => $organization->getAttribute($field),
            };

            if (! $this->sameValue($field, $current, $value)) {
                $changes[$field] = $value;
            }
        }

        return $changes;
    }

    private function sameValue(string $field, mixed $current, mixed $new): bool
    {
        if (in_array($field, ['contract_start_at', 'contract_end_at'], true)) {
            return $current !== null && $new !== null && Carbon::parse($new)->equalTo($current);
        }

        if ($field === 'entitlements') {
            $sort = fn (array $rows) => collect($rows)
                ->map(fn ($row) => ['feature_key' => $row['feature_key'], 'value_json' => $this->normalize($row['value_json'] ?? null)])
                ->sortBy('feature_key')->values()->all();

            return $sort($current) === $sort($new);
        }

        return $this->normalize($current) === $this->normalize($new);
    }

    /** Compares numbers, enums and nested arrays independent of type and key order. */
    private function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof BackedEnum => (string) $value->value,
            is_array($value) => $this->normalizeArray($value),
            is_int($value), is_float($value) => (string) (0 + $value),
            is_string($value) && is_numeric($value) => (string) (0 + $value),
            default => $value,
        };
    }

    private function normalizeArray(array $value): array
    {
        $normalized = array_map(fn ($item) => $this->normalize($item), $value);
        if (! array_is_list($normalized)) {
            ksort($normalized);
        }

        return $normalized;
    }
}
