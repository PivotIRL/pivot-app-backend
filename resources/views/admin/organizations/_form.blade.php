@php
    $pricing = $organization->pricing_config ?? [];
    $entitlementRows = old('entitlements', $organization->exists
        ? $organization->entitlements->map(fn ($entitlement) => ['feature_key' => $entitlement->feature_key, 'value_json' => $entitlement->value_json])->all()
        : []);
    if ($entitlementRows === [] || $entitlementRows === null) {
        $entitlementRows = [['feature_key' => '', 'value_json' => '']];
    }
    $selectedPackage = old('package_code', $organization->package_code?->value ?? 'STANDARD');
    $selectedType = old('organization_type', $organization->organization_type?->value ?? 'CORPORATE');
    $selectedTimezone = old('timezone', $organization->timezone ?? 'UTC');

    $existingPortalUsersById = collect($portalUsers ?? [])->keyBy('user_id');
    $oldPortalUsers = old('portal_users');
    if (is_array($oldPortalUsers)) {
        $portalUserRows = array_values(array_map(function ($row) use ($existingPortalUsersById) {
            $userId = isset($row['user_id']) && is_numeric($row['user_id']) ? (int) $row['user_id'] : null;
            $existing = $userId ? $existingPortalUsersById->get($userId) : null;

            return [
                'user_id' => $userId,
                'name' => (string) ($row['name'] ?? ''),
                'email' => (string) ($row['email'] ?? ''),
                'role' => (string) ($row['role'] ?? 'ORG_OWNER'),
                'is_disabled' => filter_var($row['is_disabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'account_status' => $existing['account_status'] ?? null,
                'last_login_at' => $existing['last_login_at'] ?? null,
                'has_password' => $existing['has_password'] ?? false,
            ];
        }, $oldPortalUsers));
    } elseif ($organization->exists) {
        $portalUserRows = collect($portalUsers ?? [])->map(fn ($row) => [
            'user_id' => $row['user_id'],
            'name' => $row['name'],
            'email' => $row['email'],
            'role' => $row['role']->value,
            'is_disabled' => $row['is_disabled'],
            'account_status' => $row['account_status'],
            'last_login_at' => $row['last_login_at'],
            'has_password' => $row['has_password'],
        ])->values()->all();
    } else {
        $portalUserRows = [];
    }

    if (! $organization->exists && $portalUserRows === []) {
        $portalUserRows = [[
            'user_id' => null,
            'name' => '',
            'email' => '',
            'role' => 'ORG_OWNER',
            'is_disabled' => false,
            'account_status' => null,
            'last_login_at' => null,
            'has_password' => false,
        ]];
    }
@endphp

@csrf

<h4 class="org-section-title" style="margin-top: 0;">Organization</h4>
<div class="org-form-grid">
    <div class="form-group">
        <label class="form-label" for="org-name">Name *</label>
        <input type="text" id="org-name" name="name" class="form-control" value="{{ old('name', $organization->name) }}" maxlength="255" required>
        @error('name')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="org-slug">Slug * <span>(letters, numbers, dashes)</span></label>
        <input type="text" id="org-slug" name="slug" class="form-control" value="{{ old('slug', $organization->slug) }}" maxlength="255" pattern="[A-Za-z0-9_\-]+" required data-auto="{{ $organization->exists ? '0' : '1' }}">
        @error('slug')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="org-type">Organization type *</label>
        <select id="org-type" name="organization_type" class="form-control" required>
            @foreach($types as $type)
            <option value="{{ $type->value }}" @selected($selectedType === $type->value)>{{ ucfirst(strtolower($type->value)) }}</option>
            @endforeach
        </select>
        @error('organization_type')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="org-account-type">Account type <span>(optional)</span></label>
        <input type="text" id="org-account-type" name="account_type" class="form-control" value="{{ old('account_type', $organization->account_type) }}" maxlength="100">
        @error('account_type')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="org-timezone">Timezone</label>
        <select id="org-timezone" name="timezone" class="form-control">
            @foreach($timezones as $timezone)
            <option value="{{ $timezone }}" @selected($selectedTimezone === $timezone)>{{ $timezone }}</option>
            @endforeach
        </select>
        @error('timezone')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="org-country">Country code <span>(optional, 2 letters)</span></label>
        <input type="text" id="org-country" name="country_code" class="form-control" value="{{ old('country_code', $organization->country_code) }}" maxlength="2" placeholder="AU" style="text-transform: uppercase;">
        @error('country_code')<small class="org-error">{{ $message }}</small>@enderror
    </div>
</div>

<h4 class="org-section-title">Contract</h4>
<div class="org-form-grid">
    <div class="form-group">
        <label class="form-label" for="org-package">Package *</label>
        <select id="org-package" name="package_code" class="form-control" required>
            @foreach($packages as $package)
            <option value="{{ $package->value }}" @selected($selectedPackage === $package->value)>{{ ucfirst(strtolower($package->value)) }}</option>
            @endforeach
        </select>
        @error('package_code')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="org-seats">Seat limit *</label>
        <input type="number" id="org-seats" name="seat_limit" class="form-control" value="{{ old('seat_limit', $organization->seat_limit) }}" min="1" required>
        @error('seat_limit')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="org-start">Contract start *</label>
        <input type="datetime-local" id="org-start" name="contract_start_at" class="form-control" value="{{ old('contract_start_at', $organization->contract_start_at?->format('Y-m-d\TH:i')) }}" required>
        <small class="org-cell-sub">A future start date makes the organization "pending" until then.</small>
        @error('contract_start_at')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="org-end">Contract end *</label>
        <input type="datetime-local" id="org-end" name="contract_end_at" class="form-control" value="{{ old('contract_end_at', $organization->contract_end_at?->format('Y-m-d\TH:i')) }}" required>
        @error('contract_end_at')<small class="org-error">{{ $message }}</small>@enderror
    </div>
</div>

<h4 class="org-section-title">Pricing <span style="color: var(--text-muted); font-weight: 400; font-size: .8rem;">(optional)</span></h4>
<div class="org-form-grid">
    <div class="form-group">
        <label class="form-label" for="org-currency">Currency <span>(3 letters)</span></label>
        <input type="text" id="org-currency" name="pricing_config[currency]" class="form-control" value="{{ old('pricing_config.currency', $pricing['currency'] ?? '') }}" maxlength="3" placeholder="AUD" style="text-transform: uppercase;">
        @error('pricing_config.currency')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="org-unit-price">Unit price</label>
        <input type="number" id="org-unit-price" name="pricing_config[unit_price]" class="form-control" value="{{ old('pricing_config.unit_price', $pricing['unit_price'] ?? '') }}" min="0" step="0.01">
        @error('pricing_config.unit_price')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="org-discount">Discount %</label>
        <input type="number" id="org-discount" name="pricing_config[discount_percent]" class="form-control" value="{{ old('pricing_config.discount_percent', $pricing['discount_percent'] ?? '') }}" min="0" max="100" step="0.01">
        @error('pricing_config.discount_percent')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="org-min-seats">Minimum seats</label>
        <input type="number" id="org-min-seats" name="pricing_config[minimum_seats]" class="form-control" value="{{ old('pricing_config.minimum_seats', $pricing['minimum_seats'] ?? '') }}" min="1">
        @error('pricing_config.minimum_seats')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="org-platform-fee">Platform fee</label>
        <input type="number" id="org-platform-fee" name="pricing_config[platform_fee]" class="form-control" value="{{ old('pricing_config.platform_fee', $pricing['platform_fee'] ?? '') }}" min="0" step="0.01">
        @error('pricing_config.platform_fee')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    @if(! empty($pricing['volume_bands']))
    <div class="form-group">
        <label class="form-label">Volume bands</label>
        <small class="org-cell-sub">{{ count($pricing['volume_bands']) }} volume band(s) are configured. They are kept unchanged and cannot be edited here.</small>
    </div>
    @endif
</div>

<div id="org-entitlements-section" style="{{ $selectedPackage === 'CUSTOM' ? '' : 'display: none;' }}">
    <h4 class="org-section-title">Entitlements <span style="color: var(--text-muted); font-weight: 400; font-size: .8rem;">(required for the Custom package)</span></h4>
    @error('entitlements')<div class="org-alert org-alert-danger" style="margin-bottom: .75rem;">{{ $message }}</div>@enderror
    <div id="org-entitlement-rows">
        @foreach($entitlementRows as $index => $row)
        @php
            $rowValue = $row['value_json'] ?? '';
            $rowValue = is_array($rowValue) ? json_encode($rowValue) : (string) $rowValue;
        @endphp
        <div class="org-entitlement-row">
            <div>
                <input type="text" name="entitlements[{{ $index }}][feature_key]" class="form-control" value="{{ $row['feature_key'] ?? '' }}" maxlength="100" placeholder="Feature key, e.g. advanced_reports">
                @error("entitlements.$index.feature_key")<small class="org-error">{{ $message }}</small>@enderror
            </div>
            <div>
                <input type="text" name="entitlements[{{ $index }}][value_json]" class="form-control" value="{{ $rowValue }}" placeholder='Value as JSON (optional), e.g. {"limit": 10}'>
                @error("entitlements.$index.value_json")<small class="org-error">{{ $message }}</small>@enderror
            </div>
            <button type="button" class="btn btn-secondary btn-sm" onclick="removeEntitlementRow(this)" title="Remove entitlement"><i class="fa-solid fa-xmark"></i></button>
        </div>
        @endforeach
    </div>
    <button type="button" class="btn btn-secondary btn-sm" onclick="addEntitlementRow()"><i class="fa-solid fa-plus"></i> Add entitlement</button>
</div>

@if(! $organization->exists)
<div style="margin-top: 1.5rem;">
    <h4 class="org-section-title" style="margin-top: 0;">Email Domains <span style="color: var(--text-muted); font-weight: 400; font-size: .8rem;">(optional)</span></h4>
    <p class="org-muted" style="margin-bottom: .75rem;">
        Configure allowed work email domains (comma or space separated, e.g. <code>digitrends.pk, digitrends.co</code>). When verified, employee invitations and work-email sign-ups are validated against these domains.
    </p>
    <div class="form-group">
        <label class="form-label" for="org-initial-domains">Domains</label>
        <input type="text"
            id="org-initial-domains"
            name="initial_domains"
            class="form-control"
            value="{{ old('initial_domains') }}"
            placeholder="digitrends.pk, digitrends.co"
            autocomplete="off">
        @error('initial_domains')<small class="org-error">{{ $message }}</small>@enderror
    </div>
    <div class="org-domain-options" style="margin-top: .5rem;">
        <label class="org-checkbox-inline">
            <input type="hidden" name="initial_domains_verify" value="0">
            <input type="checkbox" name="initial_domains_verify" value="1" @checked(old('initial_domains_verify', '1') == '1')>
            <span>Verify immediately (Admin)</span>
        </label>
        <label class="org-checkbox-inline">
            <input type="hidden" name="initial_domains_include_subdomains" value="0">
            <input type="checkbox" name="initial_domains_include_subdomains" value="1" @checked(old('initial_domains_include_subdomains') == '1')>
            <span>Include subdomains (e.g. team.digitrends.pk)</span>
        </label>
    </div>
</div>
@endif

<div id="portal-users" style="margin-top: 1.5rem;">
    <input type="hidden" name="portal_users_submitted" value="1">
    <div class="org-portal-header">
        <div>
            <h4 class="org-section-title" style="margin: 0;">Corporate Portal Contacts (Login Access) {{ $organization->exists ? '' : '*' }}</h4>
            <p class="org-muted" style="margin-top: .25rem;">
                Add one or more users who can sign in to the Corporate Portal for this organization. Each user is strictly scoped to this organization only.
            </p>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" onclick="addPortalUserRow()">
            <i class="fa-solid fa-user-plus"></i> Add Portal User
        </button>
    </div>

    @error('portal_users')
    <div class="org-alert org-alert-danger" style="margin-bottom: .75rem;">{{ $message }}</div>
    @enderror

    <div id="org-portal-user-rows">
        @foreach($portalUserRows as $index => $portalUser)
        @php
            $isExisting = ! empty($portalUser['user_id']);
            $statusValue = $portalUser['account_status']?->value;
        @endphp
        <div class="org-portal-user-row" data-existing="{{ $isExisting ? '1' : '0' }}">
            @if($isExisting)
            <input type="hidden" name="portal_users[{{ $index }}][user_id]" value="{{ $portalUser['user_id'] }}">
            @endif
            <div class="org-portal-user-row__head">
                <div class="org-portal-user-row__title">
                    <strong>{{ $isExisting ? 'Existing Portal Contact' : 'New Portal Contact' }}</strong>
                    @if($isExisting)
                        @if($statusValue === 'disabled')
                        <span class="org-cat-badge org-cat-badge--warn">Disabled</span>
                        @elseif($statusValue === 'active')
                        <span class="org-cat-badge org-cat-badge--public">Active</span>
                        @else
                        <span class="org-cat-badge org-cat-badge--muted">Pending setup</span>
                        @endif
                        @if(! empty($portalUser['last_login_at']))
                        <span class="org-cell-sub" style="display: inline; margin: 0;">Last login: {{ $portalUser['last_login_at']->format('M d, Y H:i') }}</span>
                        @endif
                    @endif
                </div>
                <button type="button" class="btn btn-secondary btn-sm" onclick="removePortalUserRow(this)" title="{{ $isExisting ? 'Revoke portal access' : 'Remove contact' }}">
                    <i class="fa-solid fa-xmark"></i> {{ $isExisting ? 'Revoke' : 'Remove' }}
                </button>
            </div>

            @error("portal_users.$index.user_id")<small class="org-error" style="margin-bottom: .5rem;">{{ $message }}</small>@enderror

            <div class="org-form-grid">
                <div class="form-group">
                    <label class="form-label">Contact name *</label>
                    <input type="text" name="portal_users[{{ $index }}][name]" class="form-control" value="{{ $portalUser['name'] }}" maxlength="255" placeholder="Jane Doe" required>
                    @error("portal_users.$index.name")<small class="org-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group">
                    <label class="form-label">Login email *</label>
                    <input type="email" name="portal_users[{{ $index }}][email]" class="form-control" value="{{ $portalUser['email'] }}" maxlength="255" placeholder="jane@company.com" autocomplete="off" required>
                    @error("portal_users.$index.email")<small class="org-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group">
                    <label class="form-label">Portal role *</label>
                    <select name="portal_users[{{ $index }}][role]" class="form-control" required>
                        @foreach($portalRoles as $portalRole)
                        <option value="{{ $portalRole->value }}" @selected(($portalUser['role'] ?? 'ORG_OWNER') === $portalRole->value)>{{ $portalRole->label() }}</option>
                        @endforeach
                    </select>
                    @error("portal_users.$index.role")<small class="org-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group">
                    <label class="form-label">
                        Portal password {{ $isExisting ? '' : '*' }}
                        @if($isExisting)<span>(leave blank to keep current)</span>@endif
                    </label>
                    <div class="org-password-group">
                        <input type="password"
                            name="portal_users[{{ $index }}][password]"
                            class="form-control org-password-input"
                            maxlength="72"
                            autocomplete="new-password"
                            placeholder="{{ $isExisting ? 'Leave blank to keep current password' : 'Min 12 chars, upper/lower/number/symbol' }}"
                            @required(! $isExisting)>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="togglePortalPassword(this)" title="Show or hide password">
                            <i class="fa-solid fa-eye"></i>
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="generatePortalPassword(this)" title="Generate strong password">
                            <i class="fa-solid fa-wand-magic-sparkles"></i>
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="copyPortalPassword(this)" title="Copy password">
                            <i class="fa-solid fa-copy"></i>
                        </button>
                    </div>
                    @error("portal_users.$index.password")<small class="org-error">{{ $message }}</small>@enderror
                </div>
            </div>

            @if($isExisting)
            <div class="org-portal-user-row__foot">
                <label class="org-checkbox-inline">
                    <input type="hidden" name="portal_users[{{ $index }}][is_disabled]" value="0">
                    <input type="checkbox" name="portal_users[{{ $index }}][is_disabled]" value="1" @checked($portalUser['is_disabled'])>
                    <span>Disable portal sign-in for this contact</span>
                </label>
            </div>
            @endif
        </div>
        @endforeach
    </div>

    <div class="org-portal-role-legend">
        <small class="org-cell-sub" style="margin: 0;">
            <strong>Password rules:</strong> At least 12 characters including uppercase, lowercase, a number, and a symbol.
            <strong>Roles:</strong>
            @foreach($portalRoles as $portalRole)
            {{ $portalRole->label() }}@if(! $loop->last) · @endif
            @endforeach
            — portal passwords are stored separately from mobile app logins.
        </small>
    </div>
</div>

<template id="org-portal-user-template">
    <div class="org-portal-user-row" data-existing="0">
        <div class="org-portal-user-row__head">
            <div class="org-portal-user-row__title">
                <strong>New Portal Contact</strong>
            </div>
            <button type="button" class="btn btn-secondary btn-sm" onclick="removePortalUserRow(this)" title="Remove contact">
                <i class="fa-solid fa-xmark"></i> Remove
            </button>
        </div>
        <div class="org-form-grid">
            <div class="form-group">
                <label class="form-label">Contact name *</label>
                <input type="text" data-name="name" class="form-control" maxlength="255" placeholder="Jane Doe" required>
            </div>
            <div class="form-group">
                <label class="form-label">Login email *</label>
                <input type="email" data-name="email" class="form-control" maxlength="255" placeholder="jane@company.com" autocomplete="off" required>
            </div>
            <div class="form-group">
                <label class="form-label">Portal role *</label>
                <select data-name="role" class="form-control" required>
                    @foreach($portalRoles as $portalRole)
                    <option value="{{ $portalRole->value }}" @selected($portalRole->value === 'ORG_ADMIN')>{{ $portalRole->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group">
                <label class="form-label">Portal password *</label>
                <div class="org-password-group">
                    <input type="password" data-name="password" class="form-control org-password-input" maxlength="72" autocomplete="new-password" placeholder="Min 12 chars, upper/lower/number/symbol" required>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="togglePortalPassword(this)" title="Show or hide password">
                        <i class="fa-solid fa-eye"></i>
                    </button>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="generatePortalPassword(this)" title="Generate strong password">
                        <i class="fa-solid fa-wand-magic-sparkles"></i>
                    </button>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="copyPortalPassword(this)" title="Copy password">
                        <i class="fa-solid fa-copy"></i>
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

<template id="org-entitlement-template">
    <div class="org-entitlement-row">
        <div><input type="text" data-name="feature_key" class="form-control" maxlength="100" placeholder="Feature key, e.g. advanced_reports"></div>
        <div><input type="text" data-name="value_json" class="form-control" placeholder='Value as JSON (optional), e.g. {"limit": 10}'></div>
        <button type="button" class="btn btn-secondary btn-sm" onclick="removeEntitlementRow(this)" title="Remove entitlement"><i class="fa-solid fa-xmark"></i></button>
    </div>
</template>

<script>
    (function() {
        const nameInput = document.getElementById('org-name');
        const slugInput = document.getElementById('org-slug');
        const packageSelect = document.getElementById('org-package');
        const entitlementsSection = document.getElementById('org-entitlements-section');

        // New organizations: fill the slug from the name until the slug is edited by hand.
        if (slugInput.dataset.auto === '1') {
            let slugTouched = slugInput.value !== '';
            slugInput.addEventListener('input', () => slugTouched = true);
            nameInput.addEventListener('input', () => {
                if (slugTouched) return;
                slugInput.value = nameInput.value.toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '')
                    .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
            });
        }

        packageSelect.addEventListener('change', () => {
            entitlementsSection.style.display = packageSelect.value === 'CUSTOM' ? '' : 'none';
        });
    })();

    let entitlementIndex = {{ count($entitlementRows) }};

    function addEntitlementRow() {
        const row = document.getElementById('org-entitlement-template').content.firstElementChild.cloneNode(true);
        row.querySelectorAll('[data-name]').forEach(input => {
            input.name = `entitlements[${entitlementIndex}][${input.dataset.name}]`;
        });
        entitlementIndex++;
        document.getElementById('org-entitlement-rows').appendChild(row);
    }

    function removeEntitlementRow(button) {
        button.closest('.org-entitlement-row').remove();
    }

    let portalUserIndex = {{ count($portalUserRows) }};

    function addPortalUserRow() {
        const container = document.getElementById('org-portal-user-rows');
        const row = document.getElementById('org-portal-user-template').content.firstElementChild.cloneNode(true);
        const isFirst = container.children.length === 0;
        row.querySelectorAll('[data-name]').forEach(input => {
            input.name = `portal_users[${portalUserIndex}][${input.dataset.name}]`;
            if (input.dataset.name === 'role' && isFirst) {
                input.value = 'ORG_OWNER';
            }
        });
        portalUserIndex++;
        container.appendChild(row);
    }

    function removePortalUserRow(button) {
        const row = button.closest('.org-portal-user-row');
        if (row.dataset.existing === '1') {
            const email = row.querySelector('input[type="email"]')?.value || 'this contact';
            if (!confirm(`Revoke Corporate Portal access for ${email} when you save changes?`)) {
                return;
            }
        }
        row.remove();
    }

    function togglePortalPassword(button) {
        const input = button.closest('.org-password-group')?.querySelector('.org-password-input');
        const icon = button.querySelector('i');
        if (!input || !icon) return;
        const showing = input.type === 'text';
        input.type = showing ? 'password' : 'text';
        icon.className = showing ? 'fa-solid fa-eye' : 'fa-solid fa-eye-slash';
    }

    function generatePortalPassword(button) {
        const group = button.closest('.org-password-group');
        const input = group?.querySelector('.org-password-input');
        if (!input) return;

        const upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        const lower = 'abcdefghjkmnpqrstuvwxyz';
        const digits = '23456789';
        const symbols = '!@#$%^&*()-_=+';
        const all = upper + lower + digits + symbols;

        const pick = (chars) => {
            const buf = new Uint32Array(1);
            window.crypto.getRandomValues(buf);
            return chars[buf[0] % chars.length];
        };

        const chars = [pick(upper), pick(lower), pick(digits), pick(symbols)];
        while (chars.length < 14) {
            chars.push(pick(all));
        }

        for (let i = chars.length - 1; i > 0; i--) {
            const buf = new Uint32Array(1);
            window.crypto.getRandomValues(buf);
            const j = buf[0] % (i + 1);
            [chars[i], chars[j]] = [chars[j], chars[i]];
        }

        input.value = chars.join('');
        input.type = 'text';
        const toggleIcon = group.querySelector('button[onclick*="togglePortalPassword"] i');
        if (toggleIcon) toggleIcon.className = 'fa-solid fa-eye-slash';
    }

    function copyPortalPassword(button) {
        const input = button.closest('.org-password-group')?.querySelector('.org-password-input');
        if (!input || !input.value) return;

        const icon = button.querySelector('i');
        const restore = () => {
            if (!icon) return;
            icon.className = 'fa-solid fa-check';
            setTimeout(() => { icon.className = 'fa-solid fa-copy'; }, 1200);
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(input.value).then(restore).catch(() => {});
        }
    }
</script>
