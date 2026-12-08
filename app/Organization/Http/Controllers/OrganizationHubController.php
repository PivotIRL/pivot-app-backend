<?php

namespace App\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Organization\Enums\MembershipStatus;
use App\Organization\Enums\OrganizationStatus;
use App\Organization\Models\Organization;
use App\Organization\Enums\ActivityStatus;
use App\Organization\Models\OrganizationEvent;
use App\Organization\Models\OrganizationMembership;
use App\Organization\Models\OrganizationNotice;
use App\Organization\Models\OrganizationWorkshop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Mobile-side organization hub endpoints (sanctum guard): notices & upcoming events for the signed-in user's active org.
 */
class OrganizationHubController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $organization = $this->activeOrganizationFor($user->id);

        if (! $organization) {
            return response()->json(['data' => ['notices' => [], 'events' => [], 'workshops' => []]]);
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
            ],
        ]);
    }

    public function workshops(Request $request): JsonResponse
    {
        $user = $request->user();
        $organization = $this->activeOrganizationFor($user->id);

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
        $organization = $this->activeOrganizationFor($user->id);

        if (! $organization || (int) $notice->organization_id !== (int) $organization->id) {
            abort(404);
        }

        $notice->markReadBy($user->id);

        return response()->json(['status' => 'read']);
    }

    public function toggleEventRsvp(Request $request, OrganizationEvent $event): JsonResponse
    {
        $user = $request->user();
        $organization = $this->activeOrganizationFor($user->id);

        if (! $organization || (int) $event->organization_id !== (int) $organization->id || ! $event->isVisibleToMembers()) {
            abort(404);
        }

        $isRsvped = $event->toggleRsvpFor($user->id);

        return response()->json(['is_rsvped' => $isRsvped]);
    }

    private function activeOrganizationFor(int $userId): ?Organization
    {
        $now = now();
        $membership = OrganizationMembership::query()
            ->with('organization')
            ->where('user_id', $userId)
            ->where('status', MembershipStatus::ACTIVE->value)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->latest('activated_at')
            ->first();

        $org = $membership?->organization;
        if (! $org || $org->trashed() || $org->status !== OrganizationStatus::ACTIVE) {
            return null;
        }
        if ($org->contract_end_at && $org->contract_end_at->lessThanOrEqualTo($now)) {
            return null;
        }

        return $org;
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
