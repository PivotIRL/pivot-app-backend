<style>
    .org-alert {
        padding: .875rem 1.25rem;
        border-radius: var(--radius-md);
        margin-bottom: 1.25rem;
        border: 1px solid
    }

    .org-alert ul {
        margin: 0;
        padding-left: 1.25rem
    }

    .org-alert-success {
        background: var(--success-bg);
        color: var(--success);
        border-color: var(--success)
    }

    .org-alert-danger {
        background: var(--danger-bg);
        color: var(--danger);
        border-color: var(--danger)
    }

    .org-alert-warning {
        background: var(--warning-bg);
        color: var(--warning);
        border-color: var(--warning)
    }

    .org-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 1rem;
        flex-wrap: wrap;
        margin-bottom: 1.25rem
    }

    .org-header h2,
    .org-header h3 {
        margin: 0;
        color: var(--text-heading);
        font-size: 1.125rem;
        font-weight: 700
    }

    .org-muted {
        margin: .35rem 0 0;
        color: var(--text-muted);
        font-size: .85rem
    }

    .org-section-title {
        margin: 1.5rem 0 .75rem;
        color: var(--text-heading);
        font-size: .95rem;
        font-weight: 700
    }

    .org-form-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 1rem
    }

    .org-form-grid .form-group {
        margin: 0
    }

    .org-form-grid .form-label span,
    .form-label span {
        color: var(--text-muted);
        font-weight: 400
    }

    .org-error {
        display: block;
        margin-top: .3rem;
        color: var(--danger);
        font-size: .8rem
    }

    .org-entitlement-row {
        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr) auto;
        gap: .75rem;
        align-items: start;
        margin-bottom: .75rem
    }

    .org-portal-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 1rem;
        flex-wrap: wrap;
        margin-bottom: .875rem
    }

    .org-portal-user-row {
        border: 1px solid var(--border-color, #e2e8f0);
        border-radius: var(--radius-md, 10px);
        padding: 1rem;
        margin-bottom: .875rem;
        background: var(--bg-main, #f8fafc)
    }

    .org-portal-user-row__head {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: .75rem;
        flex-wrap: wrap;
        margin-bottom: .75rem
    }

    .org-portal-user-row__title {
        display: flex;
        align-items: center;
        gap: .5rem;
        flex-wrap: wrap;
        color: var(--text-heading);
        font-size: .875rem
    }

    .org-portal-user-row__foot {
        margin-top: .75rem;
        padding-top: .75rem;
        border-top: 1px solid var(--border-color, #e2e8f0)
    }

    .org-password-group {
        display: flex;
        gap: .35rem;
        align-items: stretch
    }

    .org-password-group .form-control {
        flex: 1;
        min-width: 0
    }

    .org-checkbox-inline {
        display: inline-flex;
        align-items: center;
        gap: .5rem;
        font-size: .85rem;
        color: var(--text-heading);
        cursor: pointer
    }

    .org-checkbox-inline input[type="checkbox"] {
        width: 16px;
        height: 16px;
        accent-color: #249d76;
        cursor: pointer
    }

    .org-portal-role-legend {
        margin-top: .25rem
    }

    .org-domain-form {
        margin-bottom: 1rem;
        padding: .875rem;
        border: 1px solid var(--border-color, #e2e8f0);
        border-radius: var(--radius-md, 10px);
        background: var(--bg-main, #f8fafc)
    }

    .org-domain-input-row {
        display: flex;
        gap: .5rem;
        align-items: stretch
    }

    .org-domain-input-row .form-control {
        flex: 1;
        min-width: 0
    }

    .org-domain-options {
        display: flex;
        gap: 1.25rem;
        flex-wrap: wrap;
        margin-top: .6rem
    }

    .org-domain-actions {
        display: inline-flex;
        gap: .35rem;
        align-items: center;
        justify-content: flex-end
    }

    .org-details {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 1rem 1.5rem
    }

    .org-details dt {
        color: var(--text-muted);
        font-size: .75rem;
        text-transform: uppercase;
        letter-spacing: .02em
    }

    .org-details dd {
        margin: .25rem 0 0;
        color: var(--text-heading);
        font-weight: 600;
        font-size: .9rem;
        word-break: break-word
    }

    .org-stats {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 1rem;
        margin-bottom: 1.5rem
    }

    .org-stat {
        padding: 1rem 1.25rem
    }

    .org-stat-label {
        color: var(--text-muted);
        font-size: .8rem
    }

    .org-stat-value {
        color: var(--text-heading);
        font-size: 1.5rem;
        font-weight: 700;
        margin-top: .25rem
    }

    .org-cell-sub {
        display: block;
        margin-top: .2rem;
        color: var(--text-muted);
        font-size: .75rem
    }

    .org-empty {
        text-align: center;
        padding: 2rem;
        color: var(--text-muted)
    }

    .org-grid-2 {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 1.5rem;
        margin-top: 1.5rem
    }

    .org-code {
        color: var(--primary);
        font-size: .8rem;
        word-break: break-all
    }

    .org-cat-toolbar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: .75rem;
        flex-wrap: wrap;
        margin-bottom: .875rem
    }

    .org-cat-search {
        flex: 1;
        min-width: 180px;
        max-width: 280px
    }

    .org-cat-quick-actions {
        display: flex;
        gap: .4rem;
        flex-wrap: wrap;
        align-items: center
    }

    .org-cat-list {
        display: flex;
        flex-direction: column;
        gap: .5rem;
        max-height: 360px;
        overflow-y: auto;
        padding-right: .25rem;
        margin-bottom: 1rem
    }

    .org-cat-item {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: .75rem;
        padding: .625rem .875rem;
        border: 1px solid var(--border-color, #e2e8f0);
        border-radius: var(--radius-md, 10px);
        cursor: pointer;
        transition: border-color 140ms ease, background 140ms ease
    }

    .org-cat-item:hover {
        border-color: var(--primary, #249d76);
        background: var(--bg-main, #f8fafc)
    }

    .org-cat-item.is-selected {
        border-color: rgba(36, 157, 118, .45);
        background: rgba(36, 157, 118, .05)
    }

    .org-cat-item__left {
        display: flex;
        align-items: center;
        gap: .65rem;
        min-width: 0
    }

    .org-cat-item__left input[type="checkbox"] {
        width: 17px;
        height: 17px;
        accent-color: #249d76;
        flex-shrink: 0;
        cursor: pointer
    }

    .org-cat-item__name {
        font-weight: 600;
        color: var(--text-heading);
        font-size: .875rem
    }

    .org-cat-item__meta {
        display: flex;
        gap: .4rem;
        align-items: center;
        flex-wrap: wrap;
        flex-shrink: 0
    }

    .org-cat-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: .7rem;
        font-weight: 600;
        white-space: nowrap
    }

    .org-cat-badge--public {
        background: rgba(36, 157, 118, .12);
        color: #16805c
    }

    .org-cat-badge--org {
        background: rgba(99, 102, 241, .12);
        color: #4338ca
    }

    .org-cat-badge--muted {
        background: rgba(148, 163, 184, .16);
        color: var(--text-muted)
    }

    .org-cat-badge--warn {
        background: rgba(245, 158, 11, .14);
        color: #b45309
    }

    .org-cat-footer {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: .75rem;
        flex-wrap: wrap;
        padding-top: .75rem;
        border-top: 1px solid var(--border-color, #e2e8f0)
    }

    @media(max-width: 900px) {

        .org-form-grid,
        .org-details,
        .org-grid-2 {
            grid-template-columns: 1fr
        }

        .org-stats {
            grid-template-columns: repeat(2, minmax(0, 1fr))
        }

        .org-entitlement-row {
            grid-template-columns: 1fr
        }
    }
</style>
