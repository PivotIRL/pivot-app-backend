<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Models\Organization;
use App\Organization\Enums\ActivityStatus;
use App\Organization\Models\OrganizationEvent;
use App\Organization\Models\OrganizationNotice;
use App\Organization\Models\OrganizationWorkshop;
use App\Organization\Services\ActiveOrganizationResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Mobile-side organization hub endpoints (sanctum guard): notices & upcoming events for the signed-in user's active org.
 */
class OrganizationHubController extends Controller
{
    public function __construct(protected ActiveOrganizationResolver $activeOrganizations) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $organization = $this->activeOrganizations->forUser($user->id);

        if (! $organization) {
            return response()->json(['data' => [
                'notices' => [],
                'events' => [],
                'workshops' => [],
                'can_view_reports' => false,
            ]]);
        }

        $now = now();

        $notices = $organization->notices()
            ->publishedAndUnexpired($now)
            ->orderByDesc('is_pinned')
            ->orderByDesc('published_at')
            ->limit(50)
            ->get();

        $readIds = DB::table('organization_notice_reads')
            ->where('user_id', $user->id)
            ->whereIn('notice_id', $notices->pluck('id'))
            ->pluck('notice_id')
            ->flip();

        $events = $organization->events()
            ->where('is_active', true)
            ->where('status', ActivityStatus::PUBLISHED->value)
            ->where(fn ($q) => $q->where('starts_at', '>=', $now->copy()->subHours(2))
                ->orWhere(fn ($inner) => $inner->whereNotNull('ends_at')->where('ends_at', '>=', $now)))
            ->orderBy('starts_at')
            ->limit(50)
            ->get();

        $rsvpIds = DB::table('organization_event_rsvps')
            ->where('user_id', $user->id)
            ->whereIn('event_id', $events->pluck('id'))
            ->pluck('event_id')
            ->flip();

        $workshops = $this->visibleWorkshopsFor($organization, $now);

        return response()->json([
            'data' => [
                'notices' => $notices->map(
                    fn (OrganizationNotice $notice) => $notice->toApiArray(isRead: $readIds->has($notice->id))
                )->values(),
                'events' => $events->map(
                    fn (OrganizationEvent $event) => $event->toApiArray(isRsvped: $rsvpIds->has($event->id))
                )->values(),
                'workshops' => $workshops->map(
                    fn (OrganizationWorkshop $workshop) => $workshop->toHubArray()
                )->values(),
                // Whether the Reports entry may be shown. It is the same policy check the report endpoints
                // run (viewReports), so it says nothing about the user's roles. The server still decides
                // on every report request.
                'can_view_reports' => Gate::forUser($user)->allows('viewReports', $organization),
            ],
        ]);
    }

    public function workshops(Request $request): JsonResponse
    {
        $user = $request->user();
        $organization = $this->activeOrganizations->forUser($user->id);

        if (! $organization) {
            return response()->json(['data' => []]);
        }

        $workshops = $this->visibleWorkshopsFor($organization, now());

        return response()->json([
            'data' => $workshops->map(
                fn (OrganizationWorkshop $workshop) => $workshop->toHubArray()
            )->values(),
        ]);
    }

    public function markNoticeRead(Request $request, OrganizationNotice $notice): JsonResponse
    {
        $user = $request->user();
        $organization = $this->activeOrganizations->forUser($user->id);

        if (! $organization || (int) $notice->organization_id !== (int) $organization->id) {
            abort(404);
        }

        $notice->markReadBy($user->id);

        return response()->json(['status' => 'read']);
    }

    public function toggleEventRsvp(Request $request, OrganizationEvent $event): JsonResponse
    {
        $user = $request->user();
        $organization = $this->activeOrganizations->forUser($user->id);

        if (! $organization || (int) $event->organization_id !== (int) $organization->id || ! $event->isVisibleToMembers()) {
            abort(404);
        }

        $isRsvped = $event->toggleRsvpFor($user->id);

        return response()->json(['is_rsvped' => $isRsvped]);
    }

    private function visibleWorkshopsFor(Organization $organization, \Carbon\CarbonInterface $now)
    {
        return $organization->workshops()
            ->where('status', ActivityStatus::PUBLISHED->value)
            ->where(fn ($q) => $q->where('ends_at', '>=', $now)
                ->orWhere('starts_at', '>=', $now->copy()->subHours(2)))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(50)
            ->get();
    }
}
