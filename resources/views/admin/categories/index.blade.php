@extends('layouts.admin')

@section('content')
<style>
    .category-switch {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        min-height: 44px;
        padding: 5px 8px;
        border: 0;
        border-radius: 10px;
        background: transparent;
        color: var(--text-muted);
        font: inherit;
        font-size: 0.8125rem;
        font-weight: 600;
        cursor: pointer;
        white-space: nowrap;
    }
    .category-switch:hover { background: var(--bg-main); }
    .category-switch:focus-visible { outline: 3px solid #89cbb5; outline-offset: 3px; }
    .category-switch__track {
        position: relative;
        display: inline-block;
        flex-shrink: 0;
        width: 44px;
        height: 26px;
        border-radius: 999px;
        background: #cbd5e1;
        box-shadow: inset 0 1px 3px rgb(15 23 42 / 12%);
        transition: background 180ms ease;
    }
    .category-switch__thumb {
        position: absolute;
        top: 3px;
        left: 3px;
        display: grid;
        place-items: center;
        width: 20px;
        height: 20px;
        border-radius: 50%;
        background: #fff;
        box-shadow: 0 1px 4px rgb(15 23 42 / 20%);
        transition: transform 180ms ease;
    }
    .category-switch__thumb svg { width: 12px; height: 12px; opacity: 0; }
    .category-switch[aria-checked="true"] { color: #16805c; }
    .category-switch[aria-checked="true"] .category-switch__track { background: #249d76; }
    .category-switch[aria-checked="true"] .category-switch__thumb { transform: translateX(18px); }
    .category-switch[aria-checked="true"] .category-switch__thumb svg { opacity: 1; }
    .visibility-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        min-height: 34px;
        padding: 4px 12px;
        border: 1px solid transparent;
        border-radius: 999px;
        font: inherit;
        font-size: 0.75rem;
        font-weight: 600;
        cursor: pointer;
        white-space: nowrap;
        transition: opacity 150ms ease, transform 150ms ease;
    }
    .visibility-pill:hover { opacity: 0.88; }
    .visibility-pill--public {
        background: rgba(36, 157, 118, 0.12);
        color: #16805c;
        border-color: rgba(36, 157, 118, 0.28);
    }
    .visibility-pill--org {
        background: rgba(99, 102, 241, 0.12);
        color: #4338ca;
        border-color: rgba(99, 102, 241, 0.28);
    }
    @media (prefers-reduced-motion: reduce) {
        .category-switch__track, .category-switch__thumb { transition: none; }
    }
</style>
<ul class="breadcrumb">
    <li><a href="{{ route('admin.dashboard') }}">Admin</a></li>
    <li><i class="fa-solid fa-chevron-right" style="font-size: 0.65rem;"></i></li>
    <li style="color: var(--text-heading); font-weight: 600;">Category Management</li>
</ul>

@if($errors->any())
<div role="alert" style="padding: 1rem; margin-bottom: 1rem; border-radius: 8px; background: #fef2f2; color: #991b1b;">
    @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
</div>
@endif

@if(session('success'))
<div style="background: var(--success-bg); color: var(--success); padding: 0.875rem 1.25rem; border-radius: var(--radius-md); margin-bottom: 1.25rem; border: 1px solid var(--success);">
    {{ session('success') }}
</div>
@endif

<div class="card">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem;">
        <h3 style="font-size: 1.125rem; font-weight: 700;">Categories List</h3>
        <button onclick="openModal('create-category-modal')" class="btn btn-primary">
            <i class="fa-solid fa-plus"></i> Add Category
        </button>
    </div>

    <!-- Filter Form -->
    <form method="GET" action="{{ route('admin.categories.index') }}" style="display: flex; gap: 1rem; margin-bottom: 1.5rem; flex-wrap: wrap; align-items: center;">
        <div style="position: relative; flex: 1; max-width: 320px;">
            <i class="fa-solid fa-magnifying-glass" style="position: absolute; left: 0.875rem; top: 50%; transform: translateY(-50%); color: var(--text-muted); pointer-events: none;"></i>
            <input type="text" name="search" value="{{ request('search') }}" placeholder="Search category name..." class="form-control" style="padding-left: 2.375rem;" oninput="debouncedSubmit(this, 450)">
        </div>
        <select name="visibility" class="form-control" style="width: auto; min-width: 190px;" onchange="this.form.submit()">
            <option value="">All visibility</option>
            <option value="public" @selected(request('visibility') === 'public')>Public (App &amp; Orgs)</option>
            <option value="organization_only" @selected(request('visibility') === 'organization_only')>Organization Only</option>
        </select>
        @if(request('search') || request('visibility'))
            <a href="{{ route('admin.categories.index') }}" class="btn btn-secondary btn-sm" title="Clear Filters" style="height: 38px; padding: 0 0.875rem; display: inline-flex; align-items: center;">
                <i class="fa-solid fa-xmark"></i> Clear
            </a>
        @endif
    </form>

    <!-- Data Table -->
    <div class="table-wrapper">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Category</th>
                    <th>Image</th>
                    <th>Activities</th>
                    <th>Visibility</th>
                    <th>Active</th>
                    <th style="text-align: right;">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($categories as $category)
                <tr>
                    <td>
                        <div style="font-weight: 600; color: var(--text-heading);">{{ $category->name }}</div>
                        <div style="font-size: 0.75rem; color: var(--text-muted);">{{ Str::limit($category->description, 40) ?? 'No description' }}</div>
                    </td>
                    <td>
                        @if($category->image_url)
                            <img src="{{ $category->image_url }}" alt="{{ $category->name }}" width="64" height="48" loading="lazy" style="object-fit: cover; border-radius: 8px; border: 1px solid var(--border-color, #e2e8f0);">
                        @else
                            <span style="font-size: 0.75rem; color: var(--text-muted);">No image</span>
                        @endif
                    </td>
                    <td>
                        <span class="badge badge-info">{{ $category->activities_count }} Activities</span>
                    </td>
                    <td>
                        @php($isOrgOnly = $category->isOrganizationOnly())
                        <form method="POST" action="{{ route('admin.categories.visibility', $category->id) }}">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="visibility" value="{{ $isOrgOnly ? 'public' : 'organization_only' }}">
                            <button type="submit" class="visibility-pill {{ $isOrgOnly ? 'visibility-pill--org' : 'visibility-pill--public' }}" title="Click to switch visibility">
                                <i class="fa-solid {{ $isOrgOnly ? 'fa-building' : 'fa-globe' }}"></i>
                                <span>{{ $isOrgOnly ? 'Organization Only' : 'Public' }}</span>
                            </button>
                        </form>
                    </td>
                    <td>
                        <form method="POST" action="{{ route('admin.categories.active', $category->id) }}">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="active" value="{{ $category->active ? '0' : '1' }}">
                            <button type="submit" class="category-switch" role="switch" aria-checked="{{ $category->active ? 'true' : 'false' }}" aria-label="Active status for {{ $category->name }}">
                                <span class="category-switch__track" aria-hidden="true">
                                    <span class="category-switch__thumb">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><path d="m4 8 2.5 2.5L12 5"/></svg>
                                    </span>
                                </span>
                                <span>{{ $category->active ? 'Active' : 'Inactive' }}</span>
                            </button>
                        </form>
                    </td>
                    <td style="text-align: right;">
                        <div class="action-btn-group">
                            <a href="{{ route('admin.categories.show', $category->id) }}" class="btn btn-secondary btn-sm" title="View Details">
                                <i class="fa-solid fa-eye"></i>
                            </a>
                            <button type="button" onclick="editCategory({{ json_encode($category->toArray() + ['image_url' => $category->image_url]) }})" class="btn btn-secondary btn-sm" title="Edit">
                                <i class="fa-solid fa-pen"></i>
                            </button>
                            <button type="button" onclick="confirmDelete('{{ route('admin.categories.destroy', $category->id) }}')" class="btn btn-danger btn-sm" title="Delete">
                                <i class="fa-solid fa-trash"></i>
                            </button>
                        </div>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="6" style="text-align: center; padding: 2rem; color: var(--text-muted);">No categories found.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div style="margin-top: 1.25rem;">
        {{ $categories->links('partials.pagination') }}
    </div>
</div>

<!-- CREATE CATEGORY MODAL -->
<div class="modal-backdrop" id="create-category-modal">
    <div class="modal-dialog" style="max-width: 500px;">
        <div class="modal-header">
            <h3>Add New Category</h3>
            <button type="button" class="modal-close-btn" onclick="closeModal('create-category-modal')"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form action="{{ route('admin.categories.store') }}" method="POST" enctype="multipart/form-data">
            @csrf
            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label">Category Name *</label>
                    <input type="text" name="name" class="form-control" placeholder="e.g. Micro-Movement" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="create-visibility">Visibility *</label>
                    <select name="visibility" id="create-visibility" class="form-control" required>
                        <option value="public" selected>Public (Public App &amp; Organizations)</option>
                        <option value="organization_only">Organization Only (Hidden from Public App)</option>
                    </select>
                    <small style="color: var(--text-muted);">Organization Only categories never appear in the public app and only show to organizations they are assigned to.</small>
                </div>
                <div class="form-group">
                    <label class="form-label" for="create-category-image">Category image</label>
                    <img id="create-image-preview" alt="Category image preview" hidden style="width: 100%; max-height: 180px; object-fit: contain; border-radius: 10px; margin-bottom: 12px;">
                    <input type="file" name="image" id="create-category-image" class="form-control" accept="image/jpeg,image/png,image/webp" onchange="previewCategoryImage(this, 'create-image-preview')">
                    <small style="color: var(--text-muted);">JPG, PNG or WebP. Maximum 5 MB.</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" onclick="closeModal('create-category-modal')" class="btn btn-secondary">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Create Category</button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT CATEGORY MODAL -->
<div class="modal-backdrop" id="edit-category-modal">
    <div class="modal-dialog" style="max-width: 500px;">
        <div class="modal-header">
            <h3>Edit Category</h3>
            <button type="button" class="modal-close-btn" onclick="closeModal('edit-category-modal')"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form id="edit-category-form" method="POST" enctype="multipart/form-data">
            @csrf
            @method('PUT')
            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label">Category Name *</label>
                    <input type="text" name="name" id="edit-name" class="form-control" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="edit-visibility">Visibility *</label>
                    <select name="visibility" id="edit-visibility" class="form-control" required>
                        <option value="public">Public (Public App &amp; Organizations)</option>
                        <option value="organization_only">Organization Only (Hidden from Public App)</option>
                    </select>
                    <small style="color: var(--text-muted);">Organization Only categories never appear in the public app and only show to organizations they are assigned to.</small>
                </div>
                <div class="form-group">
                    <label class="form-label" for="edit-category-image">Category image</label>
                    <img id="edit-image-preview" alt="Category image preview" hidden style="width: 100%; max-height: 180px; object-fit: contain; border-radius: 10px; margin-bottom: 12px;">
                    <input type="file" name="image" id="edit-category-image" class="form-control" accept="image/jpeg,image/png,image/webp" onchange="previewCategoryImage(this, 'edit-image-preview')">
                    <small style="color: var(--text-muted);">JPG, PNG or WebP. Maximum 5 MB. Leave empty to keep the current image.</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" onclick="closeModal('edit-category-modal')" class="btn btn-secondary">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Update Category</button>
            </div>
        </form>
    </div>
</div>

<!-- DELETE MODAL -->
<div class="modal-backdrop" id="delete-modal">
    <div class="modal-dialog" style="max-width: 460px;">
        <div class="modal-header">
            <h3>Confirm Delete</h3>
            <button type="button" class="modal-close-btn" onclick="closeModal('delete-modal')"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form id="delete-form" method="POST">
            @csrf
            @method('DELETE')
            <div class="modal-body">
                <p style="font-size: 0.9375rem; color: var(--text-body); margin: 0;">Are you sure you want to delete this category record? This action cannot be undone.</p>
            </div>
            <div class="modal-footer">
                <button type="button" onclick="closeModal('delete-modal')" class="btn btn-secondary">Cancel</button>
                <button type="submit" class="btn btn-danger"><i class="fa-solid fa-trash"></i> Delete</button>
            </div>
        </form>
    </div>
</div>

<script>
    function previewCategoryImage(input, previewId) {
        const preview = document.getElementById(previewId);
        const file = input.files[0];
        if (preview.dataset.objectUrl) URL.revokeObjectURL(preview.dataset.objectUrl);
        const url = file ? URL.createObjectURL(file) : (preview.dataset.original || '');
        preview.dataset.objectUrl = file ? url : '';
        preview.src = url;
        preview.hidden = !url;
    }

    function editCategory(category) {
        const updateUrl = "{{ route('admin.categories.update', ':id') }}".replace(':id', category.id);
        document.getElementById('edit-category-form').action = updateUrl;

        document.getElementById('edit-name').value = category.name ?? '';
        document.getElementById('edit-visibility').value = category.visibility ?? 'public';

        document.getElementById('edit-category-image').value = '';
        const preview = document.getElementById('edit-image-preview');
        preview.dataset.original = category.image_url || '';
        preview.src = category.image_url || '';
        preview.hidden = !category.image_url;
        openModal('edit-category-modal');
    }

    function confirmDelete(actionUrl) {
        document.getElementById('delete-form').action = actionUrl;
        openModal('delete-modal');
    }
</script>
@endsection