@extends('layouts.admin')

@section('content')
@php
    $initialMode = old('creation_mode', 'single');
    $oldCodes = old('codes', []);
    if (! is_array($oldCodes)) {
        $oldCodes = [];
    }
    $hasMultipleCodeErrors = $errors->has('codes') || collect($errors->keys())->contains(fn ($key) => str_starts_with($key, 'codes.'));
    $codeErrorsMap = [];
    foreach ($errors->getMessages() as $field => $messages) {
        if (str_starts_with($field, 'codes.')) {
            $idx = (int) substr($field, 6);
            $codeErrorsMap[$idx] = $messages[0] ?? '';
        }
    }
    $createdModalPayload = session('created_promo_codes');
@endphp

<ul class="breadcrumb">
    <li><a href="{{ route('admin.dashboard') }}">Admin</a></li>
    <li><i class="fa-solid fa-chevron-right" style="font-size: .65rem;"></i></li>
    <li style="color: var(--text-heading); font-weight: 600;">Promo Codes</li>
</ul>

<div class="promo-layout">
    <section class="card">
        <div class="create-card-header">
            <div>
                <h2>Create Promo Code</h2>
                <p class="muted">Authorize a Pivot code to use an existing Google Play Developer-determined offer.</p>
            </div>
            <div class="mode-toggle" role="radiogroup" aria-label="Promo code creation mode">
                <label class="mode-toggle-option {{ $initialMode === 'single' ? 'is-active' : '' }}" data-mode-option="single">
                    <input type="radio" name="creation_mode_ui" value="single" {{ $initialMode === 'single' ? 'checked' : '' }}>
                    <i class="fa-solid fa-ticket"></i>
                    <span>Single Promo Code</span>
                </label>
                <label class="mode-toggle-option {{ $initialMode === 'multiple' ? 'is-active' : '' }}" data-mode-option="multiple">
                    <input type="radio" name="creation_mode_ui" value="multiple" {{ $initialMode === 'multiple' ? 'checked' : '' }}>
                    <i class="fa-solid fa-layer-group"></i>
                    <span>Multiple Promo Codes</span>
                </label>
            </div>
        </div>

        @if(session('success'))
            <div class="success-message">{{ session('success') }}</div>
        @endif

        <form id="create-promo-form" method="POST" action="{{ route('admin.promo-codes.store') }}">
            @csrf
            <input type="hidden" id="creation-mode-input" name="creation_mode" value="{{ $initialMode }}">

            <div class="form-grid">
                <div class="promo-code-field-group">
                    <div class="field-label-row">
                        <label for="single-code-input" id="promo-code-field-label">
                            Promo code
                            <span id="multiple-code-count-label" class="mode-only-multiple" style="{{ $initialMode === 'multiple' ? '' : 'display:none' }}"></span>
                        </label>
                        <button
                            type="button"
                            id="toggle-expand-codes-btn"
                            class="expand-codes-btn mode-only-multiple"
                            aria-expanded="{{ $hasMultipleCodeErrors ? 'true' : 'false' }}"
                            style="{{ $initialMode === 'multiple' ? '' : 'display:none' }}"
                        >
                            <i class="fa-solid fa-chevron-down" id="expand-codes-icon"></i>
                            <span id="expand-codes-label">Expand</span>
                        </button>
                    </div>

                    <div class="code-input-row">
                        <input
                            id="single-code-input"
                            name="code"
                            value="{{ old('code') }}"
                            placeholder="PIVOT20"
                            maxlength="100"
                            style="text-transform:uppercase; {{ $initialMode === 'multiple' ? 'display:none' : '' }}"
                            {{ $initialMode === 'multiple' ? 'disabled' : 'required' }}
                        >
                        <input
                            id="multiple-primary-code-input"
                            name="codes[]"
                            value="{{ $oldCodes[0] ?? '' }}"
                            placeholder="FGCGFHSK"
                            maxlength="100"
                            style="text-transform:uppercase; {{ $initialMode === 'multiple' ? '' : 'display:none' }}"
                            {{ $initialMode === 'multiple' ? '' : 'disabled' }}
                        >
                        <button type="button" id="open-generate-modal-btn" class="btn btn-secondary generate-code-btn">
                            <i class="fa-solid fa-wand-magic-sparkles"></i>
                            <span>Generate</span>
                        </button>
                    </div>

                    <div id="collapsed-codes-hint" class="collapsed-codes-hint" style="display:none">
                        <span id="collapsed-codes-hint-text"></span>
                        <button type="button" id="collapsed-codes-expand-link" class="inline-link-btn">Expand all</button>
                    </div>

                    <small id="multiple-primary-error" class="error" style="{{ isset($codeErrorsMap[0]) ? '' : 'display:none' }}">{{ $codeErrorsMap[0] ?? '' }}</small>
                    @error('code')<small class="error">{{ $message }}</small>@enderror
                    @error('codes')<small class="error">{{ $message }}</small>@enderror
                </div>

                <div>
                    <label for="discount-percent-input">Discount %</label>
                    <input id="discount-percent-input" type="number" name="discount_percent" value="{{ old('discount_percent') }}" min="1" max="100" placeholder="20" required>
                    @error('discount_percent')<small class="error">{{ $message }}</small>@enderror
                </div>

                <div id="multiple-codes-expanded-panel" class="multiple-codes-panel col-span-2" style="display:none">
                    <div class="multiple-codes-panel-header">
                        <div>
                            <strong id="multiple-codes-panel-title">Additional Promo Codes</strong>
                            <span class="panel-subtext">Enter or edit each individual promo code manually.</span>
                        </div>
                        <div class="panel-header-actions">
                            <button type="button" id="collapse-codes-panel-btn" class="btn btn-secondary btn-small">
                                <i class="fa-solid fa-chevron-up"></i>
                                <span>Collapse</span>
                            </button>
                        </div>
                    </div>
                    <div id="multiple-codes-extra-grid" class="multiple-codes-grid"></div>
                </div>

                <div>
                    <label for="offer-tag-input">Google Play offer tag</label>
                    <input id="offer-tag-input" name="offer_tag" value="{{ old('offer_tag') }}" placeholder="pivot-20-off" required>
                    @error('offer_tag')<small class="error">{{ $message }}</small>@enderror
                </div>

                <div>
                    <label for="max-redemptions-input">Maximum redemptions</label>
                    <input id="max-redemptions-input" type="number" name="max_redemptions" value="{{ old('max_redemptions', 1) }}" min="1" max="{{ $initialMode === 'multiple' ? 500 : '' }}" required>
                    <small id="max-redemptions-hint" class="field-hint" style="{{ $initialMode === 'multiple' ? '' : 'display:none' }}">
                        Creates this many individual promo codes (1 redemption each).
                    </small>
                    @error('max_redemptions')<small class="error">{{ $message }}</small>@enderror
                </div>

                <div>
                    <label for="assigned-user-input">Assigned user <span>(optional)</span></label>
                    <select id="assigned-user-input" name="assigned_user_id">
                        <option value="">Any eligible user</option>
                        @foreach($promoUsers as $user)
                            <option value="{{ $user->id }}" @selected((string) old('assigned_user_id') === (string) $user->id)>{{ $user->email }}{{ $user->name ? ' — '.$user->name : '' }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="applicable-product-input">Applicable product <span>(optional)</span></label>
                    <input id="applicable-product-input" name="applicable_product_id" value="{{ old('applicable_product_id') }}" placeholder="tier_2_android">
                </div>

                <div>
                    <label for="applicable-tier-input">Applicable tier <span>(optional)</span></label>
                    <input id="applicable-tier-input" name="applicable_tier" value="{{ old('applicable_tier') }}" placeholder="tier_2">
                </div>

                <div>
                    <label for="expires-at-input">Expires at <span>(optional)</span></label>
                    <input id="expires-at-input" type="datetime-local" name="expires_at" value="{{ old('expires_at') }}">
                </div>
            </div>

            <div class="toggles">
                <label><input type="checkbox" name="one_per_user" value="1" @checked(old('one_per_user', true))> One redemption per user</label>
                <label><input type="checkbox" name="active" value="1" @checked(old('active', true))> Active immediately</label>
            </div>

            <button id="submit-promo-btn" class="btn btn-primary" type="submit">
                <i class="fa-solid fa-plus"></i>
                <span id="submit-promo-btn-label">Create Promo Code</span>
            </button>
        </form>
    </section>

    <section class="card">
        <div class="table-header">
            <div>
                <h2>Promo Codes</h2>
                <p class="muted">Redemptions are counted only after a successful purchase.</p>
            </div>
        </div>
        <div style="overflow-x:auto">
            <table>
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Play offer</th>
                        <th>Uses</th>
                        <th>Expires</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($promoGroups as $group)
                        @php
                            $primary = $group['primary'];
                            $children = $group['children'];
                            $isBatch = $group['is_batch'];
                            $groupKey = $group['group_key'];
                            $batchModalData = $isBatch ? [
                                'mode' => 'multiple',
                                'discount_percent' => (int) $primary->discount_percent,
                                'offer_tag' => $primary->offer_tag,
                                'max_redemptions' => (int) $primary->max_redemptions,
                                'expires_at' => $primary->expires_at?->format('Y-m-d H:i'),
                                'codes' => $group['codes']->pluck('code')->values()->all(),
                                'title' => 'Promo Code Batch',
                            ] : null;
                        @endphp
                        <tr class="{{ $isBatch ? 'promo-parent-row' : '' }}">
                            <td>
                                @if($isBatch)
                                    <div class="batch-code-cell">
                                        <button
                                            type="button"
                                            class="batch-toggle-btn"
                                            data-batch-target="{{ $groupKey }}"
                                            aria-expanded="false"
                                            title="Toggle {{ $children->count() }} nested promo codes"
                                        >
                                            <i class="fa-solid fa-chevron-right"></i>
                                        </button>
                                        <div>
                                            <div class="batch-code-headline">
                                                <strong>{{ $primary->code }}</strong>
                                                <button
                                                    type="button"
                                                    class="batch-count-pill"
                                                    data-batch-target="{{ $groupKey }}"
                                                    aria-expanded="false"
                                                >
                                                    +{{ $children->count() }} more
                                                </button>
                                            </div>
                                            <small>{{ $primary->discount_percent }}% off · {{ $group['total_count'] }} codes</small>
                                        </div>
                                    </div>
                                @else
                                    <strong>{{ $primary->code }}</strong>
                                    <small>{{ $primary->discount_percent }}% off</small>
                                @endif
                            </td>
                            <td><code>{{ $primary->offer_tag }}</code></td>
                            <td>
                                <div>{{ $primary->redeemed_count }} / {{ $primary->max_redemptions }}</div>
                                @if($isBatch)
                                    <small>Total: {{ $group['total_redeemed'] }} / {{ $group['total_max_redemptions'] }}</small>
                                @endif
                            </td>
                            <td>{{ $primary->expires_at?->format('d M Y, H:i') ?? 'Never' }}</td>
                            <td><span class="badge badge-{{ $primary->active ? 'success' : 'warning' }}">{{ $primary->active ? 'Active' : 'Inactive' }}</span></td>
                            <td>
                                <div class="actions">
                                    @if($isBatch)
                                        <button
                                            type="button"
                                            class="btn btn-secondary btn-small open-batch-codes-btn"
                                            data-batch-payload="{{ json_encode($batchModalData) }}"
                                            title="Copy or export all {{ $group['total_count'] }} codes"
                                        >
                                            <i class="fa-regular fa-copy"></i>
                                            <span>Codes</span>
                                        </button>
                                    @endif
                                    <a class="btn btn-secondary btn-small" href="{{ route('admin.promo-codes.edit', $primary) }}" title="Edit {{ $primary->code }}">
                                        <i class="fa-solid fa-pen"></i><span>Edit</span>
                                    </a>
                                    <form method="POST" action="{{ route('admin.promo-codes.toggle-status', $primary) }}">
                                        @csrf @method('PATCH')
                                        <button class="btn btn-secondary btn-small" type="submit">{{ $primary->active ? 'Deactivate' : 'Activate' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.promo-codes.destroy', $primary) }}" onsubmit="return confirm('Delete this promo code?')">
                                        @csrf @method('DELETE')
                                        <button class="btn btn-danger btn-small" type="submit" title="Delete {{ $primary->code }}">
                                            <i class="fa-solid fa-trash"></i><span>Delete</span>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>

                        @if($isBatch)
                            @foreach($children as $child)
                                <tr class="promo-child-row" data-batch-group="{{ $groupKey }}" hidden>
                                    <td>
                                        <div class="child-code-cell">
                                            <span class="tree-connector" aria-hidden="true"></span>
                                            <div>
                                                <strong>{{ $child->code }}</strong>
                                                <small>{{ $child->discount_percent }}% off</small>
                                            </div>
                                        </div>
                                    </td>
                                    <td><code>{{ $child->offer_tag }}</code></td>
                                    <td>{{ $child->redeemed_count }} / {{ $child->max_redemptions }}</td>
                                    <td>{{ $child->expires_at?->format('d M Y, H:i') ?? 'Never' }}</td>
                                    <td><span class="badge badge-{{ $child->active ? 'success' : 'warning' }}">{{ $child->active ? 'Active' : 'Inactive' }}</span></td>
                                    <td>
                                        <div class="actions">
                                            <a class="btn btn-secondary btn-small" href="{{ route('admin.promo-codes.edit', $child) }}" title="Edit {{ $child->code }}">
                                                <i class="fa-solid fa-pen"></i><span>Edit</span>
                                            </a>
                                            <form method="POST" action="{{ route('admin.promo-codes.toggle-status', $child) }}">
                                                @csrf @method('PATCH')
                                                <button class="btn btn-secondary btn-small" type="submit">{{ $child->active ? 'Deactivate' : 'Activate' }}</button>
                                            </form>
                                            <form method="POST" action="{{ route('admin.promo-codes.destroy', $child) }}" onsubmit="return confirm('Delete this promo code?')">
                                                @csrf @method('DELETE')
                                                <button class="btn btn-danger btn-small" type="submit" title="Delete {{ $child->code }}">
                                                    <i class="fa-solid fa-trash"></i><span>Delete</span>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        @endif
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No promo codes created yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="pagination">{{ $promoGroups->links('partials.pagination') }}</div>
    </section>
</div>

<section class="card redemption-card">
    <div class="table-header">
        <div>
            <h2>Confirmed Redemptions</h2>
            <p class="muted">Successful promo-code confirmations from the API.</p>
        </div>
    </div>
    <div style="overflow-x:auto">
        <table>
            <thead>
                <tr>
                    <th>Code</th>
                    <th>User</th>
                    <th>Product ID</th>
                    <th>Transaction ID</th>
                    <th>Confirmed at</th>
                </tr>
            </thead>
            <tbody>
                @forelse($redemptions as $redemption)
                    <tr>
                        <td><strong>{{ $redemption->promoCode?->code ?? 'Unknown' }}</strong></td>
                        <td>{{ $redemption->user?->name ?: 'Unnamed user' }}</td>
                        <td><code>{{ $redemption->product_id }}</code></td>
                        <td>{{ $redemption->transaction_id }}</td>
                        <td>{{ $redemption->redeemed_at?->format('d M Y, H:i:s') ?? '—' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="empty">No confirmed redemptions yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="pagination">{{ $redemptions->links('partials.pagination') }}</div>
</section>

<!-- Generate Promo Code Modal -->
<div class="modal-backdrop" id="generate-promo-modal" role="dialog" aria-modal="true" aria-labelledby="generate-modal-title">
    <div class="modal-dialog promo-modal-dialog">
        <div class="modal-header">
            <h3 id="generate-modal-title">Generate Promo Code</h3>
            <button type="button" class="modal-close-btn" onclick="closeModal('generate-promo-modal')" aria-label="Close">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="modal-body">
            <p class="modal-subtitle" id="generate-modal-subtitle">
                Generate a unique 8-character promo code.
            </p>
            <div class="form-group" style="margin-bottom: 0.75rem;">
                <label class="form-label" for="generate-prefix-input">
                    Required word / prefix <span style="font-weight:400; color: var(--text-muted);">(optional)</span>
                </label>
                <input
                    type="text"
                    id="generate-prefix-input"
                    class="form-control"
                    placeholder="e.g. XMAS"
                    maxlength="30"
                    autocomplete="off"
                    style="text-transform: uppercase;"
                >
                <small class="field-hint" style="display:block; margin-top: 0.45rem;">
                    Leave blank for random 8-character codes (e.g. <code>FGCGFHSK</code>). Enter a word like <code>XMAS</code> to generate codes like <code>XMAS2368</code>, <code>XMAS5341</code>.
                </small>
            </div>
            <div id="generate-modal-error" class="modal-error-banner" style="display:none"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeModal('generate-promo-modal')">Cancel</button>
            <button type="button" class="btn btn-primary" id="confirm-generate-btn">
                <i class="fa-solid fa-wand-magic-sparkles"></i>
                <span id="confirm-generate-btn-label">Generate</span>
            </button>
        </div>
    </div>
</div>

<!-- Created / Batch Promo Codes Copy & CSV Modal -->
<div class="modal-backdrop" id="created-promo-codes-modal" role="dialog" aria-modal="true" aria-labelledby="created-modal-title">
    <div class="modal-dialog promo-modal-dialog promo-codes-result-dialog">
        <div class="modal-header">
            <div>
                <h3 id="created-modal-title">Promo Codes Created</h3>
                <p class="modal-header-meta" id="created-modal-meta"></p>
            </div>
            <button type="button" class="modal-close-btn" onclick="closeModal('created-promo-codes-modal')" aria-label="Close">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="modal-body">
            <div class="created-codes-toolbar">
                <span id="created-codes-count-summary"></span>
                <div class="created-codes-toolbar-actions">
                    <button type="button" class="btn btn-secondary btn-small" id="copy-all-codes-btn">
                        <i class="fa-regular fa-copy"></i>
                        <span>Copy All</span>
                    </button>
                    <button type="button" class="btn btn-primary btn-small" id="export-codes-csv-btn">
                        <i class="fa-solid fa-file-csv"></i>
                        <span>Export CSV</span>
                    </button>
                </div>
            </div>
            <div class="created-codes-list" id="created-codes-list"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="closeModal('created-promo-codes-modal')">Close</button>
        </div>
    </div>
</div>

<style>
    .promo-layout {
        display: grid;
        gap: 1.5rem;
    }

    .redemption-card {
        margin-top: 1.5rem;
    }

    .promo-layout h2,
    .redemption-card h2 {
        margin: 0;
        color: var(--text-heading);
        font-size: 1.2rem;
    }

    .muted {
        margin: .4rem 0 1.25rem;
        color: var(--text-muted);
        font-size: .85rem;
    }

    .create-card-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 1rem;
        flex-wrap: wrap;
        margin-bottom: .25rem;
    }

    .mode-toggle {
        display: inline-flex;
        padding: .25rem;
        border-radius: .75rem;
        background: var(--bg-main);
        border: 1px solid var(--border-color);
        gap: .25rem;
    }

    .mode-toggle-option {
        display: inline-flex;
        align-items: center;
        gap: .45rem;
        padding: .45rem .85rem;
        border-radius: .55rem;
        font-size: .8125rem;
        font-weight: 600;
        color: var(--text-muted);
        cursor: pointer;
        transition: var(--transition);
        user-select: none;
    }

    .mode-toggle-option input {
        position: absolute;
        opacity: 0;
        pointer-events: none;
    }

    .mode-toggle-option:hover {
        color: var(--text-heading);
    }

    .mode-toggle-option.is-active {
        background: var(--primary);
        color: #fff;
        box-shadow: var(--shadow-sm);
    }

    .form-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 1rem;
    }

    .form-grid > div {
        display: flex;
        flex-direction: column;
        gap: .4rem;
    }

    .form-grid label {
        color: var(--text-heading);
        font-size: .8125rem;
        font-weight: 600;
    }

    .form-grid label span {
        color: var(--text-muted);
        font-weight: 400;
    }

    .form-grid input,
    .form-grid select {
        border: 1px solid var(--border-color);
        border-radius: .5rem;
        background: var(--bg-surface);
        color: var(--text-heading);
        padding: .65rem .75rem;
        width: 100%;
    }

    .form-grid input:focus,
    .form-grid select:focus {
        outline: none;
        border-color: var(--primary);
        box-shadow: 0 0 0 3px rgba(59, 88, 56, 0.14);
    }

    .field-label-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: .5rem;
    }

    .expand-codes-btn {
        display: inline-flex;
        align-items: center;
        gap: .35rem;
        border: 1px solid var(--border-color);
        background: var(--bg-main);
        color: var(--primary);
        border-radius: .45rem;
        padding: .2rem .55rem;
        font-size: .75rem;
        font-weight: 600;
        cursor: pointer;
        transition: var(--transition);
    }

    .expand-codes-btn:hover {
        background: var(--primary-light);
        border-color: var(--primary-border);
    }

    .code-input-row {
        display: flex;
        align-items: stretch;
        gap: .5rem;
    }

    .code-input-row input {
        flex: 1;
        min-width: 0;
    }

    .generate-code-btn {
        padding: .55rem .85rem;
        font-size: .8125rem;
        flex-shrink: 0;
        border-radius: .5rem;
    }

    .collapsed-codes-hint {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: .5rem;
        padding: .4rem .65rem;
        border-radius: .45rem;
        background: var(--primary-light);
        color: var(--primary);
        font-size: .78rem;
        font-weight: 500;
    }

    .inline-link-btn {
        background: none;
        border: 0;
        padding: 0;
        color: var(--primary);
        font-weight: 700;
        font-size: .78rem;
        text-decoration: underline;
        cursor: pointer;
        white-space: nowrap;
    }

    .field-hint {
        color: var(--text-muted);
        font-size: .78rem;
    }

    .multiple-codes-panel {
        grid-column: 1 / -1;
        border: 1px solid var(--border-color);
        border-radius: .75rem;
        background: var(--bg-main);
        padding: 1rem;
        gap: .85rem !important;
    }

    .multiple-codes-panel-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: .75rem;
        flex-wrap: wrap;
    }

    .multiple-codes-panel-header strong {
        color: var(--text-heading);
        font-size: .875rem;
        display: block;
    }

    .panel-subtext {
        color: var(--text-muted);
        font-size: .78rem;
    }

    .multiple-codes-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(195px, 1fr));
        gap: .75rem;
        max-height: 290px;
        overflow-y: auto;
        padding-right: .25rem;
    }

    .multiple-code-item {
        display: flex;
        flex-direction: column;
        gap: .3rem;
    }

    .multiple-code-item label {
        font-size: .74rem;
        color: var(--text-muted);
        font-weight: 600;
    }

    .multiple-code-item input {
        padding: .55rem .65rem;
        font-size: .8125rem;
        text-transform: uppercase;
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    }

    .multiple-code-item input.is-invalid {
        border-color: var(--danger);
    }

    .toggles {
        display: flex;
        flex-wrap: wrap;
        gap: 1rem;
        margin: 1.25rem 0;
        color: var(--text-heading);
        font-size: .875rem;
    }

    .toggles label {
        display: flex;
        gap: .45rem;
        align-items: center;
        cursor: pointer;
    }

    .error {
        color: var(--danger);
        font-size: .78rem;
    }

    .success-message {
        padding: .75rem 1rem;
        margin-bottom: 1rem;
        border-radius: .5rem;
        background: var(--success-bg);
        color: var(--success);
        font-weight: 500;
    }

    table {
        width: 100%;
        border-collapse: collapse;
        font-size: .85rem;
    }

    th,
    td {
        padding: .8rem .5rem;
        border-bottom: 1px solid var(--border-color);
        text-align: left;
        color: var(--text-heading);
        vertical-align: middle;
    }

    th {
        font-size: .75rem;
        text-transform: uppercase;
        color: var(--text-muted);
    }

    td small {
        display: block;
        margin-top: .2rem;
        color: var(--text-muted);
    }

    code {
        color: var(--primary);
    }

    .empty {
        text-align: center;
        color: var(--text-muted);
    }

    .actions {
        display: flex;
        flex-wrap: wrap;
        gap: .4rem;
        align-items: center;
    }

    .actions form {
        margin: 0;
    }

    .btn-small {
        padding: .4rem .55rem;
        font-size: .75rem;
        white-space: nowrap;
    }

    .btn-danger {
        border: 1px solid var(--danger);
        background: transparent;
        color: var(--danger);
    }

    .btn-danger:hover {
        background: var(--danger-bg);
    }

    /* Grouped batch rows */
    .batch-code-cell {
        display: flex;
        align-items: flex-start;
        gap: .55rem;
    }

    .batch-toggle-btn {
        width: 24px;
        height: 24px;
        border-radius: .4rem;
        border: 1px solid var(--border-color);
        background: var(--bg-main);
        color: var(--text-heading);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        flex-shrink: 0;
        margin-top: .1rem;
        transition: var(--transition);
    }

    .batch-toggle-btn:hover {
        border-color: var(--primary);
        color: var(--primary);
        background: var(--primary-light);
    }

    .batch-toggle-btn i {
        font-size: .68rem;
        transition: transform 0.18s ease;
    }

    .batch-toggle-btn[aria-expanded="true"] i {
        transform: rotate(90deg);
    }

    .batch-code-headline {
        display: flex;
        align-items: center;
        gap: .45rem;
        flex-wrap: wrap;
    }

    .batch-count-pill {
        border: 1px solid var(--primary-border);
        background: var(--primary-light);
        color: var(--primary);
        border-radius: 999px;
        padding: .1rem .5rem;
        font-size: .7rem;
        font-weight: 700;
        cursor: pointer;
        transition: var(--transition);
    }

    .batch-count-pill:hover {
        background: var(--primary);
        color: #fff;
        border-color: var(--primary);
    }

    .promo-child-row {
        background: var(--bg-main);
    }

    .promo-child-row td {
        border-bottom: 1px solid var(--border-light);
        padding-top: .65rem;
        padding-bottom: .65rem;
    }

    .child-code-cell {
        display: flex;
        align-items: center;
        gap: .65rem;
        padding-left: 1.2rem;
    }

    .tree-connector {
        width: 12px;
        height: 16px;
        border-left: 2px solid var(--primary-border);
        border-bottom: 2px solid var(--primary-border);
        border-bottom-left-radius: 4px;
        flex-shrink: 0;
        margin-top: -6px;
    }

    /* Modals */
    .promo-modal-dialog {
        max-width: 520px;
    }

    .promo-codes-result-dialog {
        max-width: 600px;
    }

    .modal-subtitle {
        margin-bottom: 1rem;
        color: var(--text-muted);
        font-size: .875rem;
    }

    .modal-header-meta {
        margin-top: .2rem;
        color: var(--text-muted);
        font-size: .78rem;
    }

    .modal-error-banner {
        padding: .65rem .85rem;
        border-radius: .5rem;
        background: var(--danger-bg);
        color: var(--danger);
        font-size: .8125rem;
        margin-top: .5rem;
    }

    .created-codes-toolbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: .75rem;
        flex-wrap: wrap;
        margin-bottom: .85rem;
        font-size: .82rem;
        color: var(--text-muted);
        font-weight: 600;
    }

    .created-codes-toolbar-actions {
        display: flex;
        align-items: center;
        gap: .5rem;
    }

    .created-codes-list {
        display: flex;
        flex-direction: column;
        gap: .45rem;
        max-height: 360px;
        overflow-y: auto;
        padding-right: .2rem;
    }

    .created-code-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: .75rem;
        padding: .55rem .75rem;
        border: 1px solid var(--border-color);
        border-radius: .55rem;
        background: var(--bg-main);
    }

    .created-code-left {
        display: flex;
        align-items: center;
        gap: .65rem;
        min-width: 0;
    }

    .created-code-index {
        font-size: .75rem;
        color: var(--text-muted);
        min-width: 1.5rem;
    }

    .created-code-value {
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        font-size: .92rem;
        font-weight: 700;
        color: var(--text-heading);
        letter-spacing: .04em;
        word-break: break-all;
    }

    .copy-feedback-active {
        border-color: var(--success) !important;
        color: var(--success) !important;
        background: var(--success-bg) !important;
    }

    @media (max-width: 768px) {
        .form-grid {
            grid-template-columns: 1fr;
        }

        .multiple-codes-panel {
            grid-column: 1 / -1;
        }
    }
</style>
@endsection

@push('scripts')
<script>
(function () {
    const generateUrl = @json(route('admin.promo-codes.generate'));
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const initialMode = @json($initialMode);
    const oldCodes = @json(array_values($oldCodes));
    const codeErrorsMap = @json($codeErrorsMap);
    const hasMultipleCodeErrors = @json($hasMultipleCodeErrors);
    const createdModalPayload = @json($createdModalPayload);

    const form = document.getElementById('create-promo-form');
    const creationModeInput = document.getElementById('creation-mode-input');
    const modeOptions = document.querySelectorAll('.mode-toggle-option');
    const singleCodeInput = document.getElementById('single-code-input');
    const multiplePrimaryInput = document.getElementById('multiple-primary-code-input');
    const maxRedemptionsInput = document.getElementById('max-redemptions-input');
    const maxRedemptionsHint = document.getElementById('max-redemptions-hint');
    const multipleCountLabel = document.getElementById('multiple-code-count-label');
    const toggleExpandBtn = document.getElementById('toggle-expand-codes-btn');
    const expandCodesIcon = document.getElementById('expand-codes-icon');
    const expandCodesLabel = document.getElementById('expand-codes-label');
    const collapsedHint = document.getElementById('collapsed-codes-hint');
    const collapsedHintText = document.getElementById('collapsed-codes-hint-text');
    const collapsedExpandLink = document.getElementById('collapsed-codes-expand-link');
    const expandedPanel = document.getElementById('multiple-codes-expanded-panel');
    const expandedPanelTitle = document.getElementById('multiple-codes-panel-title');
    const collapsePanelBtn = document.getElementById('collapse-codes-panel-btn');
    const extraGrid = document.getElementById('multiple-codes-extra-grid');
    const primaryErrorEl = document.getElementById('multiple-primary-error');
    const submitBtnLabel = document.getElementById('submit-promo-btn-label');

    // Generate modal elements
    const openGenerateBtn = document.getElementById('open-generate-modal-btn');
    const generateModalTitle = document.getElementById('generate-modal-title');
    const generateModalSubtitle = document.getElementById('generate-modal-subtitle');
    const generatePrefixInput = document.getElementById('generate-prefix-input');
    const generateModalError = document.getElementById('generate-modal-error');
    const confirmGenerateBtn = document.getElementById('confirm-generate-btn');
    const confirmGenerateBtnLabel = document.getElementById('confirm-generate-btn-label');

    // Created / Batch modal elements
    const createdModalTitle = document.getElementById('created-modal-title');
    const createdModalMeta = document.getElementById('created-modal-meta');
    const createdCodesCountSummary = document.getElementById('created-codes-count-summary');
    const createdCodesList = document.getElementById('created-codes-list');
    const copyAllCodesBtn = document.getElementById('copy-all-codes-btn');
    const exportCodesCsvBtn = document.getElementById('export-codes-csv-btn');

    let currentMode = initialMode === 'multiple' ? 'multiple' : 'single';
    let isExpanded = Boolean(hasMultipleCodeErrors);
    let multipleValues = oldCodes.length > 0 ? oldCodes.slice() : [''];
    let activeResultPayload = null;

    function getMultipleCount() {
        const parsed = parseInt(maxRedemptionsInput.value, 10);
        if (Number.isNaN(parsed) || parsed < 1) {
            return 1;
        }
        return Math.min(parsed, 500);
    }

    function syncMultipleValuesFromDom() {
        if (currentMode !== 'multiple') return;
        multipleValues[0] = (multiplePrimaryInput.value || '').trim().toUpperCase();
        const extraInputs = extraGrid.querySelectorAll('input[data-code-index]');
        extraInputs.forEach((input) => {
            const idx = parseInt(input.getAttribute('data-code-index'), 10);
            if (!Number.isNaN(idx)) {
                multipleValues[idx] = (input.value || '').trim().toUpperCase();
            }
        });
    }

    function renderExtraCodeFields() {
        const count = getMultipleCount();
        while (multipleValues.length < count) {
            multipleValues.push('');
        }
        multipleValues = multipleValues.slice(0, count);

        multiplePrimaryInput.value = multipleValues[0] || '';
        extraGrid.innerHTML = '';

        for (let i = 1; i < count; i++) {
            const wrapper = document.createElement('div');
            wrapper.className = 'multiple-code-item';

            const label = document.createElement('label');
            label.setAttribute('for', `multiple-code-input-${i}`);
            label.textContent = `Promo code #${i + 1}`;

            const input = document.createElement('input');
            input.type = 'text';
            input.id = `multiple-code-input-${i}`;
            input.name = 'codes[]';
            input.maxLength = 100;
            input.placeholder = `CODE #${i + 1}`;
            input.value = multipleValues[i] || '';
            input.setAttribute('data-code-index', String(i));
            input.disabled = currentMode !== 'multiple';

            if (codeErrorsMap[i]) {
                input.classList.add('is-invalid');
            }

            input.addEventListener('input', () => {
                multipleValues[i] = input.value.toUpperCase();
                input.classList.remove('is-invalid');
                updateCollapsedHint();
            });

            wrapper.appendChild(label);
            wrapper.appendChild(input);

            if (codeErrorsMap[i]) {
                const err = document.createElement('small');
                err.className = 'error';
                err.textContent = codeErrorsMap[i];
                wrapper.appendChild(err);
            }

            extraGrid.appendChild(wrapper);
        }

        updateMultipleUiState();
    }

    function updateCollapsedHint() {
        const count = getMultipleCount();
        if (currentMode !== 'multiple' || count <= 1 || isExpanded) {
            collapsedHint.style.display = 'none';
            return;
        }

        const extraCount = count - 1;
        const filledExtra = multipleValues.slice(1, count).filter((v) => v && v.trim() !== '').length;
        if (filledExtra === extraCount) {
            collapsedHintText.textContent = `+${extraCount} more promo ${extraCount === 1 ? 'code' : 'codes'} ready (collapsed)`;
        } else if (filledExtra > 0) {
            collapsedHintText.textContent = `${filledExtra} of ${extraCount} additional ${extraCount === 1 ? 'code' : 'codes'} filled (collapsed)`;
        } else {
            collapsedHintText.textContent = `${extraCount} additional ${extraCount === 1 ? 'field' : 'fields'} collapsed — click Generate or Expand`;
        }
        collapsedHint.style.display = 'flex';
    }

    function updateMultipleUiState() {
        const isMultiple = currentMode === 'multiple';
        const count = getMultipleCount();

        creationModeInput.value = currentMode;

        modeOptions.forEach((opt) => {
            const optMode = opt.getAttribute('data-mode-option');
            const active = optMode === currentMode;
            opt.classList.toggle('is-active', active);
            const radio = opt.querySelector('input[type="radio"]');
            if (radio) radio.checked = active;
        });

        singleCodeInput.style.display = isMultiple ? 'none' : '';
        singleCodeInput.disabled = isMultiple;
        singleCodeInput.required = !isMultiple;

        multiplePrimaryInput.style.display = isMultiple ? '' : 'none';
        multiplePrimaryInput.disabled = !isMultiple;

        extraGrid.querySelectorAll('input[name="codes[]"]').forEach((input) => {
            input.disabled = !isMultiple;
        });

        maxRedemptionsHint.style.display = isMultiple ? '' : 'none';
        if (isMultiple) {
            maxRedemptionsInput.setAttribute('max', '500');
        } else {
            maxRedemptionsInput.removeAttribute('max');
        }

        if (isMultiple) {
            multipleCountLabel.style.display = '';
            multipleCountLabel.textContent = `(${count} ${count === 1 ? 'code' : 'codes'})`;
            submitBtnLabel.textContent = count > 1 ? `Create ${count} Promo Codes` : 'Create Promo Code';
        } else {
            multipleCountLabel.style.display = 'none';
            submitBtnLabel.textContent = 'Create Promo Code';
        }

        if (isMultiple && count > 1) {
            toggleExpandBtn.style.display = 'inline-flex';
            toggleExpandBtn.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
            expandCodesLabel.textContent = isExpanded ? 'Collapse' : `Expand (${count})`;
            expandCodesIcon.className = isExpanded ? 'fa-solid fa-chevron-up' : 'fa-solid fa-chevron-down';
            expandedPanel.style.display = isExpanded ? 'flex' : 'none';
            expandedPanelTitle.textContent = `Additional Promo Codes (#2 – #${count})`;
        } else {
            toggleExpandBtn.style.display = 'none';
            expandedPanel.style.display = 'none';
        }

        if (!isMultiple && primaryErrorEl) {
            primaryErrorEl.style.display = 'none';
        }

        updateCollapsedHint();
    }

    function setMode(nextMode) {
        if (nextMode === currentMode) return;

        if (nextMode === 'multiple') {
            const singleVal = (singleCodeInput.value || '').trim().toUpperCase();
            if (singleVal && !multipleValues[0]) {
                multipleValues[0] = singleVal;
            }
            currentMode = 'multiple';
            renderExtraCodeFields();
        } else {
            syncMultipleValuesFromDom();
            if (!singleCodeInput.value.trim() && multipleValues[0]) {
                singleCodeInput.value = multipleValues[0];
            }
            currentMode = 'single';
            updateMultipleUiState();
        }
    }

    modeOptions.forEach((opt) => {
        opt.addEventListener('click', () => {
            const mode = opt.getAttribute('data-mode-option');
            if (mode) setMode(mode);
        });
    });

    multiplePrimaryInput.addEventListener('input', () => {
        multipleValues[0] = multiplePrimaryInput.value.toUpperCase();
        if (primaryErrorEl) primaryErrorEl.style.display = 'none';
    });

    maxRedemptionsInput.addEventListener('input', () => {
        if (currentMode === 'multiple') {
            syncMultipleValuesFromDom();
            renderExtraCodeFields();
        }
    });

    function toggleExpand(forceState) {
        isExpanded = typeof forceState === 'boolean' ? forceState : !isExpanded;
        updateMultipleUiState();
    }

    toggleExpandBtn.addEventListener('click', () => toggleExpand());
    collapsedExpandLink.addEventListener('click', () => toggleExpand(true));
    collapsePanelBtn.addEventListener('click', () => toggleExpand(false));

    // Form submit validation guard for multiple mode
    form.addEventListener('submit', (e) => {
        if (currentMode !== 'multiple') {
            return;
        }

        syncMultipleValuesFromDom();
        const count = getMultipleCount();
        let firstEmptyIdx = -1;

        for (let i = 0; i < count; i++) {
            if (!multipleValues[i] || multipleValues[i].trim() === '') {
                firstEmptyIdx = i;
                break;
            }
        }

        if (firstEmptyIdx !== -1) {
            e.preventDefault();
            if (firstEmptyIdx === 0) {
                if (primaryErrorEl) {
                    primaryErrorEl.textContent = 'Please enter Promo code #1 or click Generate.';
                    primaryErrorEl.style.display = '';
                }
                multiplePrimaryInput.focus();
            } else {
                toggleExpand(true);
                const targetInput = document.getElementById(`multiple-code-input-${firstEmptyIdx}`);
                if (targetInput) {
                    targetInput.classList.add('is-invalid');
                    targetInput.focus();
                    targetInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                if (primaryErrorEl) {
                    primaryErrorEl.textContent = `Please fill in Promo code #${firstEmptyIdx + 1} (or click Generate to fill all ${count} codes).`;
                    primaryErrorEl.style.display = '';
                }
            }
        }
    });

    // Generate Modal Logic
    openGenerateBtn.addEventListener('click', () => {
        const count = currentMode === 'multiple' ? getMultipleCount() : 1;
        generateModalTitle.textContent = count > 1 ? `Generate ${count} Promo Codes` : 'Generate Promo Code';
        generateModalSubtitle.textContent = count > 1
            ? `Generate ${count} unique 8-character promo codes. They will populate all ${count} fields automatically.`
            : 'Generate a unique 8-character promo code.';
        confirmGenerateBtnLabel.textContent = count > 1 ? `Generate ${count} Codes` : 'Generate Code';
        generateModalError.style.display = 'none';
        generateModalError.textContent = '';
        openModal('generate-promo-modal');
        setTimeout(() => generatePrefixInput.focus(), 60);
    });

    generatePrefixInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            confirmGenerateBtn.click();
        }
    });

    confirmGenerateBtn.addEventListener('click', async () => {
        const count = currentMode === 'multiple' ? getMultipleCount() : 1;
        const prefix = (generatePrefixInput.value || '').trim().toUpperCase();

        generateModalError.style.display = 'none';
        generateModalError.textContent = '';
        confirmGenerateBtn.disabled = true;
        const originalLabel = confirmGenerateBtnLabel.textContent;
        confirmGenerateBtnLabel.textContent = 'Generating...';

        try {
            const response = await fetch(generateUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({ prefix, count }),
            });

            const data = await response.json();
            if (!response.ok) {
                throw new Error(data.message || 'Could not generate promo codes.');
            }

            const generated = Array.isArray(data.codes) ? data.codes : [];
            if (generated.length === 0) {
                throw new Error('No promo codes were returned.');
            }

            if (currentMode === 'single') {
                singleCodeInput.value = generated[0];
            } else {
                multipleValues = generated.slice(0, count);
                if (primaryErrorEl) primaryErrorEl.style.display = 'none';
                renderExtraCodeFields();
            }

            closeModal('generate-promo-modal');
        } catch (error) {
            generateModalError.textContent = error.message || 'Failed to generate promo codes.';
            generateModalError.style.display = 'block';
        } finally {
            confirmGenerateBtn.disabled = false;
            confirmGenerateBtnLabel.textContent = originalLabel;
        }
    });

    // Clipboard helper with non-HTTPS fallback
    async function copyTextToClipboard(text) {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
            return;
        }
        const textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.style.position = 'fixed';
        textarea.style.left = '-9999px';
        document.body.appendChild(textarea);
        textarea.focus();
        textarea.select();
        document.execCommand('copy');
        document.body.removeChild(textarea);
    }

    function flashCopyButton(button, copiedText) {
        const originalHtml = button.innerHTML;
        button.classList.add('copy-feedback-active');
        button.innerHTML = `<i class="fa-solid fa-check"></i><span>${copiedText}</span>`;
        setTimeout(() => {
            button.classList.remove('copy-feedback-active');
            button.innerHTML = originalHtml;
        }, 1600);
    }

    function escapeCsvCell(value) {
        const str = value === null || value === undefined ? '' : String(value);
        if (/[",\r\n]/.test(str)) {
            return '"' + str.replace(/"/g, '""') + '"';
        }
        return str;
    }

    function openResultCodesModal(payload) {
        if (!payload || !Array.isArray(payload.codes) || payload.codes.length === 0) {
            return;
        }

        activeResultPayload = payload;
        const count = payload.codes.length;
        createdModalTitle.textContent = payload.title || (count > 1 ? `${count} Promo Codes Created` : 'Promo Code Created');

        const metaParts = [];
        if (payload.discount_percent) metaParts.push(`${payload.discount_percent}% off`);
        if (payload.offer_tag) metaParts.push(payload.offer_tag);
        if (payload.expires_at) metaParts.push(`Expires ${payload.expires_at}`);
        createdModalMeta.textContent = metaParts.join(' · ');

        createdCodesCountSummary.textContent = `${count} ${count === 1 ? 'code' : 'codes'} (one per line)`;
        createdCodesList.innerHTML = '';

        payload.codes.forEach((code, idx) => {
            const row = document.createElement('div');
            row.className = 'created-code-row';

            const left = document.createElement('div');
            left.className = 'created-code-left';

            const indexSpan = document.createElement('span');
            indexSpan.className = 'created-code-index';
            indexSpan.textContent = `${idx + 1}.`;

            const codeSpan = document.createElement('span');
            codeSpan.className = 'created-code-value';
            codeSpan.textContent = code;

            left.appendChild(indexSpan);
            left.appendChild(codeSpan);

            const copyBtn = document.createElement('button');
            copyBtn.type = 'button';
            copyBtn.className = 'btn btn-secondary btn-small';
            copyBtn.innerHTML = '<i class="fa-regular fa-copy"></i><span>Copy</span>';
            copyBtn.addEventListener('click', async () => {
                try {
                    await copyTextToClipboard(code);
                    flashCopyButton(copyBtn, 'Copied');
                } catch (_) {}
            });

            row.appendChild(left);
            row.appendChild(copyBtn);
            createdCodesList.appendChild(row);
        });

        openModal('created-promo-codes-modal');
    }

    copyAllCodesBtn.addEventListener('click', async () => {
        if (!activeResultPayload || !activeResultPayload.codes?.length) return;
        try {
            await copyTextToClipboard(activeResultPayload.codes.join('\n'));
            flashCopyButton(copyAllCodesBtn, 'Copied All');
        } catch (_) {}
    });

    exportCodesCsvBtn.addEventListener('click', () => {
        if (!activeResultPayload || !activeResultPayload.codes?.length) return;
        const headers = ['Code', 'Discount %', 'Offer Tag', 'Max Redemptions', 'Expires At'];
        const rows = [headers.map(escapeCsvCell).join(',')];

        activeResultPayload.codes.forEach((code) => {
            rows.push([
                code,
                activeResultPayload.discount_percent ?? '',
                activeResultPayload.offer_tag ?? '',
                activeResultPayload.max_redemptions ?? 1,
                activeResultPayload.expires_at ?? 'Never',
            ].map(escapeCsvCell).join(','));
        });

        const csvContent = '\uFEFF' + rows.join('\r\n');
        const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        const dateStamp = new Date().toISOString().slice(0, 10);
        link.href = url;
        link.download = `promo-codes-${dateStamp}.csv`;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
    });

    // Table nested row expand/collapse toggles
    document.querySelectorAll('[data-batch-target]').forEach((trigger) => {
        trigger.addEventListener('click', () => {
            const batchKey = trigger.getAttribute('data-batch-target');
            if (!batchKey) return;

            const childRows = document.querySelectorAll(`tr.promo-child-row[data-batch-group="${CSS.escape(batchKey)}"]`);
            const nextExpanded = trigger.getAttribute('aria-expanded') !== 'true';

            childRows.forEach((row) => {
                row.hidden = !nextExpanded;
            });

            document.querySelectorAll(`[data-batch-target="${CSS.escape(batchKey)}"]`).forEach((btn) => {
                btn.setAttribute('aria-expanded', nextExpanded ? 'true' : 'false');
            });
        });
    });

    // Open Copy/CSV modal from any existing batch row in the table
    document.querySelectorAll('.open-batch-codes-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            try {
                const payload = JSON.parse(btn.getAttribute('data-batch-payload') || '{}');
                openResultCodesModal(payload);
            } catch (_) {}
        });
    });

    // Initialize form state on page load
    if (currentMode === 'multiple') {
        renderExtraCodeFields();
    } else {
        updateMultipleUiState();
    }

    // Auto-open created promo codes modal right after creating promo code(s)
    if (createdModalPayload && Array.isArray(createdModalPayload.codes) && createdModalPayload.codes.length > 0) {
        openResultCodesModal(createdModalPayload);
    }
})();
</script>
@endpush
