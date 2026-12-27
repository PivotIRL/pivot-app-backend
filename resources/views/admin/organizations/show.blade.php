@extends('layouts.admin')

@section('title', $organization->name.' - Pivot Admin Dashboard')

@section('content')
<ul class="breadcrumb">
    <li><a href="{{ route('admin.dashboard') }}">Admin</a></li>
    <li><i class="fa-solid fa-chevron-right" style="font-size: 0.65rem;"></i></li>
    <li><a href="{{ route('admin.organizations.index') }}">Organizations</a></li>
    <li><i class="fa-solid fa-chevron-right" style="font-size: 0.65rem;"></i></li>
    <li style="color: var(--text-heading); font-weight: 600;">{{ $organization->name }}</li>
</ul>

@if(session('success'))
<div class="org-alert org-alert-success">{{ session('success') }}</div>
@endif

@if($errors->any())
<div class="org-alert org-alert-danger">
    <ul>
        @foreach($errors->all() as $error)
        <li>{{ $error }}</li>
        @endforeach
    </ul>
</div>
@endif

@php($pricing = $organization->pricing_config ?? [])

<div class="card">
    <div class="org-header">
        <div>
            <h2>{{ $organization->name }} @include('admin.organizations._status-badge', ['status' => $organization->status])</h2>
            <p class="org-muted">{{ $organization->slug }} · ID {{ $organization->id }}</p>
        </div>
        <div class="action-btn-group">
            <a href="{{ route('admin.organizations.index') }}" class="btn btn-secondary"><i class="fa-solid fa-arrow-left"></i> Back</a>
            <a href="{{ route('admin.organizations.edit', $organization) }}" class="btn btn-primary"><i class="fa-solid fa-pen"></i> Edit</a>
            <button type="button" class="btn btn-danger"
                data-action="{{ route('admin.organizations.destroy', $organization) }}"
                data-name="{{ $organization->name }}"
                data-members="{{ $organization->active_members_count }}"
                onclick="openDeleteOrganization(this)">
                <i class="fa-solid fa-trash"></i> Delete
            </button>
        </div>
    </div>

    <div class="org-stats">
        <div class="card org-stat">
            <div class="org-stat-label">Seats used</div>
            <div class="org-stat-value">{{ $organization->active_members_count }} / {{ $organization->seat_limit }}</div>
        </div>
        <div class="card org-stat">
            <div class="org-stat-label">All memberships</div>
            <div class="org-stat-value">{{ $organization->total_members_count }}</div>
        </div>
        <div class="card org-stat">
            <div class="org-stat-label">Pending invitations</div>
            <div class="org-stat-value">{{ $organization->pending_invitations_count }}</div>
        </div>
        <div class="card org-stat">
            <div class="org-stat-label">Redemption codes</div>
            <div class="org-stat-value">{{ $organization->redemption_codes_count }}</div>
        </div>
    </div>

    <dl class="org-details">
        <div>
            <dt>Organization type</dt>
            <dd>{{ ucfirst(strtolower($organization->organization_type?->value ?? '—')) }}</dd>
        </div>
        <div>
            <dt>Account type</dt>
            <dd>{{ $organization->account_type ?: '—' }}</dd>
        </div>
        <div>
            <dt>Package</dt>
            <dd>{{ ucfirst(strtolower($organization->package_code?->value ?? '—')) }}</dd>
        </div>
        <div>
            <dt>Contract start</dt>
            <dd>{{ $organization->contract_start_at?->format('M d, Y H:i') ?? '—' }}</dd>
        </div>
        <div>
            <dt>Contract end</dt>
            <dd>{{ $organization->contract_end_at?->format('M d, Y H:i') ?? '—' }}</dd>
        </div>
        <div>
            <dt>Timezone / Country</dt>
            <dd>{{ $organization->timezone ?: 'UTC' }} / {{ $organization->country_code ?: '—' }}</dd>
        </div>
        <div>
            <dt>Organization roles</dt>
            <dd>{{ $organization->active_role_assignments_count }} active</dd>
        </div>
        <div>
            <dt>Created</dt>
            <dd>{{ $organization->created_at?->format('M d, Y H:i') ?? '—' }}{{ $organization->creator ? ' by '.$organization->creator->name : '' }}</dd>
        </div>
        <div>
            <dt>Last updated</dt>
            <dd>{{ $organization->updated_at?->format('M d, Y H:i') ?? '—' }}</dd>
        </div>
    </dl>

    <h4 class="org-section-title">Pricing</h4>
    @if($pricing === [])
    <p class="org-muted">No pricing configured.</p>
    @else
    <dl class="org-details">
        @foreach(['currency' => 'Currency', 'unit_price' => 'Unit price', 'discount_percent' => 'Discount %', 'minimum_seats' => 'Minimum seats', 'platform_fee' => 'Platform fee'] as $key => $label)
        @isset($pricing[$key])
        <div>
            <dt>{{ $label }}</dt>
            <dd>{{ $pricing[$key] }}</dd>
        </div>
        @endisset
        @endforeach
        @if(! empty($pricing['volume_bands']))
        <div>
            <dt>Volume bands</dt>
            <dd>
                @foreach($pricing['volume_bands'] as $band)
                <span class="org-cell-sub">From {{ $band['minimum_seats'] ?? '?' }} seats: {{ $band['unit_price'] ?? '?' }}{{ isset($band['discount_percent']) ? ' ('.$band['discount_percent'].'% off)' : '' }}</span>
                @endforeach
            </dd>
        </div>
        @endif
    </dl>
    @endif

    @if($organization->package_code === \App\Organization\Enums\Package::CUSTOM)
    <h4 class="org-section-title">Entitlements</h4>
    @if($organization->entitlements->isEmpty())
    <p class="org-muted">No entitlements.</p>
    @else
    <div class="table-wrapper">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Feature key</th>
                    <th>Value</th>
                </tr>
            </thead>
            <tbody>
                @foreach($organization->entitlements as $entitlement)
                <tr>
                    <td><strong>{{ $entitlement->feature_key }}</strong></td>
                    <td><code class="org-code">{{ $entitlement->value_json === null ? '—' : json_encode($entitlement->value_json) }}</code></td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @endif
    @endif
</div>

<div class="card" style="margin-top: 1.5rem;">
    <div class="org-header">
        <div>
            <h3>Corporate Portal Logins</h3>
            <p class="org-muted">Contacts with login access to the Corporate Portal for this organization only.</p>
        </div>
        <a href="{{ route('admin.organizations.edit', $organization) }}#portal-users" class="btn btn-secondary btn-sm">
            <i class="fa-solid fa-user-pen"></i> Manage Logins
        </a>
    </div>
    <div class="table-wrapper">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Contact</th>
                    <th>Login Email</th>
                    <th>Role</th>
                    <th>Portal Status</th>
                    <th>Last Login</th>
                    <th>Added</th>
                </tr>
            </thead>
            <tbody>
                @forelse($portalUsers as $portalUser)
                @php($statusValue = $portalUser['account_status']?->value)
                <tr>
                    <td><strong>{{ $portalUser['name'] ?: '—' }}</strong></td>
                    <td><code class="org-code">{{ $portalUser['email'] }}</code></td>
                    <td>
                        <span class="org-cat-badge {{ $portalUser['role']->value === 'ORG_OWNER' ? 'org-cat-badge--org' : 'org-cat-badge--muted' }}">
                            {{ $portalUser['role']->label() }}
                        </span>
                    </td>
                    <td>
                        @if($statusValue === 'disabled')
                        <span class="org-cat-badge org-cat-badge--warn">Disabled</span>
                        @elseif($statusValue === 'active')
                        <span class="org-cat-badge org-cat-badge--public">Active</span>
                        @else
                        <span class="org-cat-badge org-cat-badge--muted">Pending setup</span>
                        @endif
                    </td>
                    <td>{{ $portalUser['last_login_at']?->format('M d, Y H:i') ?? 'Never' }}</td>
                    <td>{{ $portalUser['assigned_at']?->format('M d, Y') ?? '—' }}</td>
                </tr>
                @empty
                <tr>
                    <td colspan="6" class="org-empty">
                        No Corporate Portal logins configured yet.
                        <a href="{{ route('admin.organizations.edit', $organization) }}#portal-users">Add portal contacts</a>
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="org-grid-2">
    <div class="card">
        <div class="org-header">
            <h3>Contracts</h3>
        </div>
        <div class="table-wrapper">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Period</th>
                        <th>Package</th>
                        <th>Seats</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($contracts as $contract)
                    <tr>
                        <td>{{ $contract->starts_at?->format('M d, Y') ?? '—' }} – {{ $contract->ends_at?->format('M d, Y') ?? '—' }}</td>
                        <td>{{ ucfirst(strtolower($contract->package_code?->value ?? '—')) }}</td>
                        <td>{{ $contract->seat_limit }}</td>
                        <td>@include('admin.organizations._status-badge', ['status' => $contract->status])</td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="4" class="org-empty">No contracts.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card" id="domains">
        <div class="org-header">
            <div>
                <h3>Domains</h3>
                <p class="org-muted">Verified domains (e.g. <code>digitrends.pk</code>, <code>digitrends.co</code>) restrict employee invitations and enable work-email onboarding.</p>
            </div>
        </div>

        <form method="POST" action="{{ route('admin.organizations.domains.store', $organization) }}" class="org-domain-form">
            @csrf
            <div class="org-domain-input-row">
                <input type="text"
                    name="domain"
                    class="form-control"
                    value="{{ old('domain') }}"
                    placeholder="e.g. digitrends.pk, digitrends.co"
                    autocomplete="off"
                    required>
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="fa-solid fa-plus"></i> Add Domain
                </button>
            </div>
            @error('domain')<small class="org-error" style="margin-bottom: .4rem;">{{ $message }}</small>@enderror
            <div class="org-domain-options">
                <label class="org-checkbox-inline">
                    <input type="checkbox" name="verify_immediately" value="1" @checked(old('domain') !== null ? old('verify_immediately') : true)>
                    <span>Verify immediately (Admin)</span>
                </label>
                <label class="org-checkbox-inline">
                    <input type="checkbox" name="include_subdomains" value="1" @checked(old('include_subdomains'))>
                    <span>Include subdomains</span>
                </label>
            </div>
        </form>

        <div class="table-wrapper">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Domain</th>
                        <th>Status</th>
                        <th style="text-align: right;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($organization->domains as $domain)
                    @php($isVerified = $domain->status === \App\Organization\Enums\OrganizationDomainStatus::VERIFIED)
                    <tr>
                        <td>
                            <div style="display: flex; align-items: center; gap: .4rem; flex-wrap: wrap;">
                                <strong>{{ $domain->domain }}</strong>
                                @if($domain->is_primary)
                                <span class="org-cat-badge org-cat-badge--org">Primary</span>
                                @endif
                                @if($domain->include_subdomains)
                                <span class="org-cat-badge org-cat-badge--muted">+ Subdomains</span>
                                @endif
                            </div>
                            @if(! $isVerified && $domain->verification_token)
                            <span class="org-cell-sub">TXT <code>_pivot-verification.{{ $domain->domain }}</code> → <code>{{ $domain->verification_token }}</code></span>
                            @endif
                        </td>
                        <td>
                            @include('admin.organizations._status-badge', ['status' => $domain->status])
                            @if($isVerified && $domain->verification_method)
                            <span class="org-cell-sub">{{ str_replace('_', ' ', $domain->verification_method) }}</span>
                            @endif
                        </td>
                        <td style="text-align: right; white-space: nowrap;">
                            <div class="org-domain-actions">
                                @if(! $isVerified)
                                <form method="POST" action="{{ route('admin.organizations.domains.verify', [$organization, $domain]) }}" style="display: inline;">
                                    @csrf
                                    <button type="submit" class="btn btn-secondary btn-sm" title="Verify domain manually">
                                        <i class="fa-solid fa-check"></i> Verify
                                    </button>
                                </form>
                                @elseif(! $domain->is_primary)
                                <form method="POST" action="{{ route('admin.organizations.domains.primary', [$organization, $domain]) }}" style="display: inline;">
                                    @csrf
                                    <button type="submit" class="btn btn-secondary btn-sm" title="Set as primary domain">
                                        Set Primary
                                    </button>
                                </form>
                                @endif
                                <form method="POST" action="{{ route('admin.organizations.domains.destroy', [$organization, $domain]) }}" style="display: inline;" onsubmit="return confirm('Remove domain {{ $domain->domain }}? New users with this domain will no longer match this organization.');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-danger btn-sm" title="Remove domain">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="3" class="org-empty">No domains configured yet. Add one above (for example <code>digitrends.pk</code>, <code>digitrends.co</code>).</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="org-grid-2">
    <div class="card">
        <div class="org-header">
            <div>
                <h3>Assigned Categories</h3>
                <p class="org-muted">Only challenges from these selected categories will show when members of this organization log in to play.</p>
            </div>
            <span class="org-cat-badge {{ $appCategoriesConfigured ? 'org-cat-badge--org' : 'org-cat-badge--public' }}" id="app-cat-status-badge">
                {{ $appCategoriesConfigured ? 'Custom: '.count($assignedAppCategoryIds).' selected' : 'Default: All public categories ('.count($assignedAppCategoryIds).')' }}
            </span>
        </div>

        <form method="POST" action="{{ route('admin.organizations.categories.update', $organization) }}" id="org-app-categories-form">
            @csrf
            @method('PUT')

            <div class="org-cat-toolbar">
                <input type="text" class="form-control org-cat-search" placeholder="Filter categories..." oninput="filterOrgCategories('app-cat-list', this.value)">
                <div class="org-cat-quick-actions">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="selectPublicOrgCategories('app-cat-list')">Select All Public</button>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="clearOrgCategories('app-cat-list')">Clear</button>
                </div>
            </div>

            <div class="org-cat-list" id="app-cat-list">
                @forelse($allCategories as $category)
                @php($isChecked = in_array((int) $category->id, $assignedAppCategoryIds, true))
                @php($isPublic = $category->isPublic())
                <label class="org-cat-item {{ $isChecked ? 'is-selected' : '' }}"
                    data-name="{{ strtolower($category->name) }}"
                    data-public="{{ $isPublic ? '1' : '0' }}"
                    data-active="{{ $category->active ? '1' : '0' }}"
                    data-id="{{ $category->id }}">
                    <span class="org-cat-item__left">
                        <input type="checkbox"
                            name="category_ids[]"
                            value="{{ $category->id }}"
                            @checked($isChecked)
                            onchange="toggleOrgCategoryRow(this)">
                        <span class="org-cat-item__name">{{ $category->name }}</span>
                    </span>
                    <span class="org-cat-item__meta">
                        <span class="org-cat-badge {{ $isPublic ? 'org-cat-badge--public' : 'org-cat-badge--org' }}">
                            {{ $isPublic ? 'Public' : 'Org Only' }}
                        </span>
                        @if(! $category->active)
                        <span class="org-cat-badge org-cat-badge--warn">Inactive</span>
                        @endif
                        <span class="org-cat-badge org-cat-badge--muted">{{ $category->activities_count }} activities</span>
                    </span>
                </label>
                @empty
                <div class="org-empty">No categories available yet.</div>
                @endforelse
            </div>

            <div class="org-cat-footer">
                <div>
                    @if($appCategoriesConfigured)
                    <button type="submit" name="reset_to_default" value="1" class="btn btn-secondary btn-sm">
                        <i class="fa-solid fa-rotate-left"></i> Reset to All Public
                    </button>
                    @else
                    <span class="org-cell-sub" style="margin: 0;">Using all active public categories by default.</span>
                    @endif
                </div>
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="fa-solid fa-check"></i> Save Assigned Categories
                </button>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="org-header">
            <div>
                <h3>Focus Session Challenges</h3>
                <p class="org-muted">Choose which category challenges appear in this organization's Team Focus Session activity list.</p>
            </div>
            <span class="org-cat-badge {{ $focusCategoriesConfigured ? 'org-cat-badge--org' : 'org-cat-badge--public' }}" id="focus-cat-status-badge">
                {{ $focusCategoriesConfigured ? 'Custom: '.count($assignedFocusCategoryIds).' selected' : 'Default: All public categories ('.count($assignedFocusCategoryIds).')' }}
            </span>
        </div>

        <form method="POST" action="{{ route('admin.organizations.focus-categories.update', $organization) }}" id="org-focus-categories-form">
            @csrf
            @method('PUT')

            <div class="org-cat-toolbar">
                <input type="text" class="form-control org-cat-search" placeholder="Filter categories..." oninput="filterOrgCategories('focus-cat-list', this.value)">
                <div class="org-cat-quick-actions">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="matchAppOrgCategories()">Match Assigned</button>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="selectPublicOrgCategories('focus-cat-list')">All Public</button>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="clearOrgCategories('focus-cat-list')">Clear</button>
                </div>
            </div>

            <div class="org-cat-list" id="focus-cat-list">
                @forelse($allCategories as $category)
                @php($isFocusChecked = in_array((int) $category->id, $assignedFocusCategoryIds, true))
                @php($isPublic = $category->isPublic())
                @php($focusReady = $focusReadyCounts[(int) $category->id] ?? 0)
                <label class="org-cat-item {{ $isFocusChecked ? 'is-selected' : '' }}"
                    data-name="{{ strtolower($category->name) }}"
                    data-public="{{ $isPublic ? '1' : '0' }}"
                    data-active="{{ $category->active ? '1' : '0' }}"
                    data-id="{{ $category->id }}">
                    <span class="org-cat-item__left">
                        <input type="checkbox"
                            name="focus_category_ids[]"
                            value="{{ $category->id }}"
                            @checked($isFocusChecked)
                            onchange="toggleOrgCategoryRow(this)">
                        <span class="org-cat-item__name">{{ $category->name }}</span>
                    </span>
                    <span class="org-cat-item__meta">
                        <span class="org-cat-badge {{ $isPublic ? 'org-cat-badge--public' : 'org-cat-badge--org' }}">
                            {{ $isPublic ? 'Public' : 'Org Only' }}
                        </span>
                        @if(! $category->active)
                        <span class="org-cat-badge org-cat-badge--warn">Inactive</span>
                        @endif
                        <span class="org-cat-badge {{ $focusReady > 0 ? 'org-cat-badge--public' : 'org-cat-badge--muted' }}" title="Activities between 15 and 20 minutes">
                            {{ $focusReady }} focus-ready (15–20m)
                        </span>
                        <span class="org-cat-badge org-cat-badge--muted">{{ $category->activities_count }} total</span>
                    </span>
                </label>
                @empty
                <div class="org-empty">No categories available yet.</div>
                @endforelse
            </div>

            <div class="org-cat-footer">
                <div>
                    @if($focusCategoriesConfigured)
                    <button type="submit" name="reset_to_default" value="1" class="btn btn-secondary btn-sm">
                        <i class="fa-solid fa-rotate-left"></i> Reset to All Public
                    </button>
                    @else
                    <span class="org-cell-sub" style="margin: 0;">Using all active public categories by default.</span>
                    @endif
                </div>
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="fa-solid fa-check"></i> Save Focus Categories
                </button>
            </div>
        </form>
    </div>
</div>

<div class="card" style="margin-top: 1.5rem;">
    <div class="org-header">
        <div>
            <h3>Recent Activity</h3>
            <p class="org-muted">The 10 most recent audit log entries.</p>
        </div>
    </div>
    <div class="table-wrapper">
        <table class="data-table">
            <thead>
                <tr>
                    <th>When</th>
                    <th>Action</th>
                    <th>By</th>
                </tr>
            </thead>
            <tbody>
                @forelse($auditLogs as $log)
                @php($actorType = $log->actor_type?->value)
                <tr>
                    <td>{{ $log->created_at?->format('M d, Y H:i') ?? '—' }}</td>
                    <td><code class="org-code">{{ $log->action?->value }}</code></td>
                    <td>
                        @if($log->actor)
                        {{ $log->actor->name }}<span class="org-cell-sub">{{ str_replace('_', ' ', $actorType) }}</span>
                        @elseif($actorType === 'admin')
                        {{ $log->metadata['admin_name'] ?? 'Pivot Admin' }}<span class="org-cell-sub">admin dashboard</span>
                        @else
                        {{ ucfirst($actorType ?? 'system') }}
                        @endif
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="3" class="org-empty">No activity yet.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<script>
    function toggleOrgCategoryRow(checkbox) {
        const row = checkbox.closest('.org-cat-item');
        if (row) row.classList.toggle('is-selected', checkbox.checked);
    }

    function filterOrgCategories(listId, query) {
        const term = (query || '').trim().toLowerCase();
        document.querySelectorAll(`#${listId} .org-cat-item`).forEach(row => {
            row.style.display = !term || (row.dataset.name || '').includes(term) ? '' : 'none';
        });
    }

    function selectPublicOrgCategories(listId) {
        document.querySelectorAll(`#${listId} .org-cat-item`).forEach(row => {
            const cb = row.querySelector('input[type="checkbox"]');
            if (!cb) return;
            cb.checked = row.dataset.public === '1' && row.dataset.active === '1';
            row.classList.toggle('is-selected', cb.checked);
        });
    }

    function clearOrgCategories(listId) {
        document.querySelectorAll(`#${listId} .org-cat-item`).forEach(row => {
            const cb = row.querySelector('input[type="checkbox"]');
            if (!cb) return;
            cb.checked = false;
            row.classList.remove('is-selected');
        });
    }

    function matchAppOrgCategories() {
        const selectedIds = new Set();
        document.querySelectorAll('#app-cat-list input[type="checkbox"]:checked').forEach(cb => {
            selectedIds.add(cb.value);
        });
        document.querySelectorAll('#focus-cat-list .org-cat-item').forEach(row => {
            const cb = row.querySelector('input[type="checkbox"]');
            if (!cb) return;
            cb.checked = selectedIds.has(cb.value);
            row.classList.toggle('is-selected', cb.checked);
        });
    }
</script>

@include('admin.organizations._delete-modal')
@include('admin.organizations._styles')
@endsection
