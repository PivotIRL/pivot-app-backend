<?php

namespace App\Organization\Services;

use App\Models\User;
use App\Organization\Enums\ActivityStatus;
use App\Organization\Enums\ActivityTimeframe;
use App\Organization\Enums\AuditAction;
use App\Organization\Exceptions\OrganizationActionException;
use App\Organization\Models\Organization;
use App\Organization\Repositories\Contracts\OrganizationEventRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrganizationEventService extends OrganizationActivityService
{
    /** Fields the Organization Hub never had. Changing one of these on an event that has ended is refused. */
    private const NEWER_FIELDS = ['status', 'format', 'category', 'capacity'];

    public function __construct(
        OrganizationEventRepositoryInterface $events,
        AuditLogger $audit,
        OrganizationActivityImageStorage $images,
    ) {
        parent::__construct($events, $audit, $images);
    }

    protected function type(): string
    {
        return 'event';
    }

    protected function auditActions(): array
    {
        return [
            'created' => AuditAction::ORGANIZATION_EVENT_CREATED,
            'updated' => AuditAction::ORGANIZATION_EVENT_UPDATED,
            'cancelled' => AuditAction::ORGANIZATION_EVENT_CANCELLED,
            'deleted' => AuditAction::ORGANIZATION_EVENT_DELETED,
        ];
    }

    /**
     * Every event of the organization, soonest first, as the Hub list always returned them. The filters are optional.
     * $membersView keeps only what members may see: no drafts, and no event the Hub hides (is_active false).
     *
     * @return Collection<int, \App\Organization\Models\OrganizationEvent>
     */
    public function all(
        Organization $organization,
        ?ActivityStatus $status,
        ?ActivityTimeframe $when,
        ?string $search,
        bool $membersView = false,
    ): Collection {
        return $organization->events()
            ->with('creator:id,name')
            ->addSelect(['organization_events.*', 'rsvp_count' => DB::table('organization_event_rsvps')
                ->selectRaw('count(*)')
                ->whereColumn('event_id', 'organization_events.id')])
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($membersView, fn ($query) => $query
                ->where('status', '!=', ActivityStatus::DRAFT)
                ->where('is_active', true))
            ->when($when === ActivityTimeframe::UPCOMING, fn ($query) => $query->upcoming())
            ->when($when === ActivityTimeframe::PAST, fn ($query) => $query->past())
            ->when($search !== null, fn ($query) => $query->whereLike('title', '%'.addcslashes($search, '\\%_').'%'))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * An edit that only touches the Hub's original fields is never refused because the event has ended, as before.
     * The newer fields follow the full rules: ended events are locked, status changes are checked, and the
     * capacity cannot drop below the number of RSVPs.
     */
    public function update(Organization $organization, Model $record, array $data, User $actor): Model
    {
        return DB::transaction(function () use ($organization, $record, $data, $actor) {
            $record = $this->records->lock($record);

            if (array_intersect_key($data, array_flip(self::NEWER_FIELDS)) !== [] && $record->hasEnded()) {
                throw OrganizationActionException::activityEnded($this->type());
            }

            $from = $record->status;
            $record->fill($data);

            if (! $from->canChangeTo($record->status)) {
                throw OrganizationActionException::invalidActivityStatusChange($this->type(), $from, $record->status);
            }

            $this->assertValidResult($record, $from, $data);

            if (array_key_exists('format', $data)) {
                $record->fill($this->clearUnusedPlace([], $record->format));
            }

            $changed = array_keys($record->getDirty());

            if ($changed !== []) {
                $this->records->save($record);

                $cancelled = $from !== $record->status && $record->status === ActivityStatus::CANCELLED;
                $this->recordChange($cancelled ? 'cancelled' : 'updated', $organization, $record, $actor, ['changed' => $changed]);
            }

            return $this->show($record);
        });
    }

    private function assertValidResult(Model $record, ActivityStatus $from, array $data): void
    {
        $errors = [];

        // The place a format needs is only checked when the format is part of this request.
        if (array_key_exists('format', $data)) {
            $errors = OrganizationActivityRules::errors($record->format, $record->location, $record->meeting_url, null, null, false);
        }

        if ((array_key_exists('starts_at', $data) || array_key_exists('ends_at', $data)) && $record->ends_at?->lte($record->starts_at)) {
            $errors['ends_at'] = 'The end date must be after the start date.';
        }

        if ($from === ActivityStatus::DRAFT && $record->status === ActivityStatus::PUBLISHED && $record->starts_at->lte(now())) {
            $errors['status'] = 'A draft whose start date has passed cannot be published.';
        }

        if (array_key_exists('capacity', $data) && $record->capacity !== null && $record->capacity < $record->registeredCount()) {
            $errors['capacity'] = 'The capacity cannot be lower than the number of RSVPs.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
