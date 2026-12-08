<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Models\Organization;
use App\Organization\Models\OrganizationNotice;
use App\Organization\Services\OrganizationAccessService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Dashboard endpoints for organization notices. Not related to Global Announcements.
 *
 * Members (read-only access) only reach index and show, and see only what the mobile Hub shows them:
 * published, unexpired notices. Any other notice answers 404 exactly like a missing one.
 */
class OrganizationNoticeController extends Controller
{
    public function __construct(
        protected OrganizationAccessService $access,
    ) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('readNotices', $organization);

        $notices = $organization->notices()
            ->when(
                $this->access->hasMemberAccessOnly($request->user(), $organization),
                fn ($query) => $query->publishedAndUnexpired(),
            )
            ->orderByDesc('is_pinned')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (OrganizationNotice $notice) => $notice->toApiArray())
            ->values();

        return response()->json(['data' => $notices]);
    }

    public function show(Request $request, Organization $organization, OrganizationNotice $notice): JsonResponse
    {
        Gate::authorize('readNotices', $organization);

        if ($this->access->hasMemberAccessOnly($request->user(), $organization) && ! $notice->isPublishedAndUnexpired()) {
            throw (new ModelNotFoundException)->setModel(OrganizationNotice::class, [$notice->getKey()]);
        }

        return response()->json(['data' => $notice->toApiArray()]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('manageNotices', $organization);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:5000'],
            'category' => ['nullable', 'string', 'max:60'],
            'is_pinned' => ['sometimes', 'boolean'],
            'published_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $notice = $organization->notices()->create([
            'title' => trim($data['title']),
            'body' => trim($data['body']),
            'category' => isset($data['category']) ? trim($data['category']) : null,
            'is_pinned' => (bool) ($data['is_pinned'] ?? false),
            'published_at' => $data['published_at'] ?? now(),
            'expires_at' => $data['expires_at'] ?? null,
            'created_by' => $request->user()?->id,
        ]);

        return response()->json(['data' => $notice->toApiArray()], 201);
    }

    public function update(Request $request, Organization $organization, OrganizationNotice $notice): JsonResponse
    {
        Gate::authorize('manageNotices', $organization);

        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:180'],
            'body' => ['sometimes', 'required', 'string', 'max:5000'],
            'category' => ['nullable', 'string', 'max:60'],
            'is_pinned' => ['sometimes', 'boolean'],
            'expires_at' => ['nullable', 'date'],
        ]);

        $notice->fill($data)->save();

        return response()->json(['data' => $notice->fresh()->toApiArray()]);
    }

    public function destroy(Organization $organization, OrganizationNotice $notice): JsonResponse
    {
        Gate::authorize('manageNotices', $organization);

        $notice->delete();

        return response()->json(['message' => 'Notice deleted.']);
    }
}
